<?php

declare(strict_types=1);

namespace OCA\ReidelCrm\Service;

use OCA\ReidelCrm\AppInfo\Application;
use OCA\ReidelCrm\Db\ContactMapper;
use OCA\ReidelCrm\Db\ProjectMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;
use Psr\Log\LoggerInterface;

/**
 * Adopts Windmill-created case folders into the CRM.
 *
 * The Windmill intake pipeline writes a machine-readable `.case_meta.json` at
 * the root of every new case folder under `Law_Firm/Case_Files/<folder>`.
 * This service walks those folders (via a background sweep) and links the
 * case to the CRM:
 *
 *   - finds the CRM contact created by the intake vCard import (by Tally
 *     submission id first, then by email) — it does NOT create contacts;
 *   - fills any blank contact fields from the meta file and records
 *     `submission_id` so the two systems share a join key;
 *   - creates the CRM project linked to the case folder and to the Deck card
 *     whose title equals the folder name (searched on the configured client
 *     project boards);
 *   - is idempotent: a folder that already has a project (by folder node id
 *     or submission id) is skipped.
 *
 * If the contact does not exist yet the folder is skipped and retried on the
 * next sweep — Windmill creates the case file before the contact card, so the
 * ordering is expected.
 */
class CaseAdoptionService {

	private const META_FILENAME = '.case_meta.json';

	public function __construct(
		private IAppConfig $appConfig,
		private IUserManager $userManager,
		private IRootFolder $rootFolder,
		private ContactCacheService $contacts,
		private ContactMapper $contactMapper,
		private ProjectMapper $projectMapper,
		private ProjectService $projectService,
		private ActivityService $activity,
		private IDBConnection $db,
		private ISystemTagObjectMapper $tagMapper,
		private ISystemTagManager $tagManager,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Scan every user's case-files root and adopt any folder that has a
	 * `.case_meta.json` but no CRM project yet.
	 *
	 * @return array{scanned:int, adopted:int, already:int, noContact:int, other:int}
	 */
	public function scanAll(): array {
		$caseFilesPath = trim((string)$this->appConfig->getValueString(
			Application::APP_ID, 'case_files_path', 'Law_Firm/Case_Files',
		), '/');
		if ($caseFilesPath === '') {
			$caseFilesPath = 'Law_Firm/Case_Files';
		}

		$stats = ['scanned' => 0, 'adopted' => 0, 'already' => 0, 'noContact' => 0, 'other' => 0];

		$this->userManager->callForAllUsers(function (IUser $user) use ($caseFilesPath, &$stats): void {
			$uid = $user->getUID();
			try {
				$userFolder = $this->rootFolder->getUserFolder($uid);
				if (!$userFolder->nodeExists($caseFilesPath)) {
					return;
				}
				$caseRoot = $userFolder->get($caseFilesPath);
				if (!$caseRoot instanceof Folder) {
					return;
				}
				foreach ($caseRoot->getDirectoryListing() as $child) {
					if (!$child instanceof Folder || !$child->nodeExists(self::META_FILENAME)) {
						continue;
					}
					$stats['scanned']++;
					try {
						$result = $this->adoptFolder($child, $uid);
					} catch (\Throwable $e) {
						$this->logger->warning(
							'CaseAdoptionService: adopt failed for ' . $child->getPath() . ': ' . $e->getMessage(),
							['exception' => $e],
						);
						$stats['other']++;
						continue;
					}
					switch ($result) {
						case 'adopted':
							$stats['adopted']++;
							break;
						case 'already':
							$stats['already']++;
							break;
						case 'no_contact':
							$stats['noContact']++;
							break;
						default:
							$stats['other']++;
					}
				}
			} catch (\Throwable $e) {
				$this->logger->debug(
					'CaseAdoptionService: scan failed for user ' . $uid . ': ' . $e->getMessage(),
				);
			}
		});

		return $stats;
	}

	/**
	 * Adopt one case folder. Returns one of: adopted | already | no_contact | other.
	 */
	public function adoptFolder(Folder $folder, string $ownerId): string {
		$folderName = $folder->getName();
		$folderId   = $folder->getId();

		if (!$folder->nodeExists(self::META_FILENAME)) {
			return 'other';
		}
		$raw = $folder->get(self::META_FILENAME)->getContent();
		$meta = json_decode($raw, true);
		if (!is_array($meta)) {
			$this->logger->warning('CaseAdoptionService: invalid .case_meta.json in ' . $folder->getPath());
			return 'other';
		}

		$submissionId = trim((string)($meta['submission_id'] ?? ''));
		$email        = trim((string)($meta['email'] ?? ''));

		// ── Idempotency ───────────────────────────────────────────────
		if (!empty($this->projectMapper->findByFolderNodeId($folderId))) {
			return 'already';
		}
		if ($submissionId !== '' && $this->projectMapper->findBySubmissionId($submissionId) !== null) {
			return 'already';
		}

		// ── Contact (must already exist — created by the intake vCard import)
		$contact = null;
		if ($submissionId !== '') {
			$contact = $this->contactMapper->findBySubmissionId($submissionId);
		}
		if ($contact === null && $email !== '') {
			$contact = $this->contacts->findByEmail($email);
		}
		if ($contact === null) {
			// The vCard import has not happened yet; the next sweep will retry.
			return 'no_contact';
		}

		// ── Enrich the contact from the meta file ────────────────────
		// Blank contact fields are filled in; the submission id is always
		// backfilled when it differs (it is the cross-system join key).
		$changed = false;
		if ($submissionId !== '' && $contact->getSubmissionId() !== $submissionId) {
			$contact->setSubmissionId($submissionId);
			$changed = true;
		}
		$formId = trim((string)($meta['form_id'] ?? ''));
		if ($formId !== '' && ($contact->getFormId() === null || $contact->getFormId() === '')) {
			$contact->setFormId($formId);
			$changed = true;
		}
		$fillable = [
			'email'      => [$email, fn () => $contact->getEmail(), fn ($v) => $contact->setEmail($v)],
			'first_name' => [trim((string)($meta['first_name'] ?? '')), fn () => $contact->getFirstName(), fn ($v) => $contact->setFirstName($v)],
			'last_name'  => [trim((string)($meta['last_name'] ?? '')), fn () => $contact->getLastName(), fn ($v) => $contact->setLastName($v)],
			'phone'      => [trim((string)($meta['phone'] ?? '')), fn () => $contact->getPhone(), fn ($v) => $contact->setPhone($v)],
		];
		foreach ($fillable as [$value, $getter, $setter]) {
			if ($value === '') {
				continue;
			}
			$current = $getter();
			if ($current === null || $current === '') {
				$setter($value);
				$changed = true;
			}
		}
		if ($changed) {
			$contact->setUpdatedAt(time());
			$this->contactMapper->update($contact);
		}

		// ── Deck card (title == folder name) on the client-project boards ──
		$deck = $this->findDeckCardByTitle($folderName);

		// ── Trigger systemtag (Business Sale / FDD Review / …) ────────
		// The tag Windmill applied is the authoritative project type; the
		// meta `project` value is only a fallback when no trigger tag is set.
		$systemTag = $this->resolveTriggerTag($folderId);

		// ── Create the linked project ─────────────────────────────────
		$data = [
			'projectName'    => $folderName,
			'projectType'    => $systemTag ?? (trim((string)($meta['project'] ?? '')) ?: null),
			'status'         => 'active',
			'folderNodeId'   => $folderId,
			'assignedUserId' => $contact->getOwnerId(),
			'submissionId'   => $submissionId !== '' ? $submissionId : null,
			'folderName'     => $folderName,
			'systemTag'      => $systemTag,
			'formId'         => trim((string)($meta['form_id'] ?? '')) ?: null,
			'intakeDate'     => trim((string)($meta['intake_date'] ?? '')) ?: null,
			'clientDocsLink' => trim((string)($meta['client_docs_link'] ?? '')) ?: null,
		];
		if ($deck !== null) {
			$data['deckCardId']  = $deck['cardId'];
			$data['deckBoardId'] = $deck['boardId'];
		}

		$project = $this->projectService->create($contact->getId(), $data, $ownerId);

		// Append the CRM record IDs to .case_meta.json so the intake file
		// becomes the single place that maps the whole case together.
		$this->writeBackMetaIds($folder, $meta, [
			'crm_contact_id'   => $contact->getId(),
			'crm_project_id'   => $project->getId(),
			'crm_deck_card_id' => $deck['cardId'] ?? null,
			'crm_adopted_at'   => gmdate('Y-m-d\\TH:i:s\\Z'),
		]);

		$this->activity->log(
			contactCacheId: $contact->getId(),
			type: ActivityService::TYPE_CASE_ADOPTED,
			summary: sprintf('Case %s adopted from intake metadata', $folderName),
			projectId: $project->getId(),
			metadata: [
				'submission_id'    => $submissionId !== '' ? $submissionId : null,
				'folder_name'      => $folderName,
				'system_tag'       => $systemTag,
				'deck_card_id'     => $deck['cardId'] ?? null,
				'form_id'          => $meta['form_id'] ?? null,
				'intake_date'      => $meta['intake_date'] ?? null,
				'client_docs_link' => $meta['client_docs_link'] ?? null,
			],
			source: 'windmill',
			actorUserId: $ownerId,
		);

		return 'adopted';
	}

	/**
	 * Resolve the client-project systemtag currently applied to the folder.
	 *
	 * Returns the tag NAME (Business Sale / Compliance Memo / FDD Review /
	 * Franchise Exit) or null when none of the configured trigger tags is on
	 * the folder. Used as the authoritative project type at adoption time.
	 */
	private function resolveTriggerTag(int $folderId): ?string {
		$allowed = $this->getTriggerTagNames();
		if ($allowed === []) {
			return null;
		}
		try {
			$tagIdsByObject = $this->tagMapper->getTagIdsForObjects([(string)$folderId], 'files');
			$tagIds = $tagIdsByObject[(string)$folderId] ?? [];
		} catch (\Throwable $e) {
			$this->logger->debug('CaseAdoptionService: tag lookup failed: ' . $e->getMessage());
			return null;
		}
		if (empty($tagIds)) {
			return null;
		}
		try {
			$tags = $this->tagManager->getTagsByIds($tagIds);
		} catch (\Throwable $e) {
			return null;
		}
		foreach ($tags as $tag) {
			$name = trim($tag->getName());
			if (in_array(mb_strtolower($name), $allowed, true)) {
				return $name;
			}
		}
		return null;
	}

	/** @return string[] lower-cased trigger tag names */
	private function getTriggerTagNames(): array {
		$raw = (string)$this->appConfig->getValueString(
			Application::APP_ID, 'case_adoption_tags', 'Business Sale,Compliance Memo,FDD Review,Franchise Exit',
		);
		if (trim($raw) === '') {
			$raw = 'Business Sale,Compliance Memo,FDD Review,Franchise Exit';
		}
		$names = [];
		foreach (explode(',', $raw) as $part) {
			$name = mb_strtolower(trim($part));
			if ($name !== '') {
				$names[] = $name;
			}
		}
		return array_values(array_unique($names));
	}

	/**
	 * Merge the CRM record ids into .case_meta.json (never replaces the file).
	 *
	 * Dot-files are skipped by NodeWrittenListener, so this write does not
	 * generate a spurious "file uploaded" activity entry.
	 *
	 * @param array<string, mixed> $meta     parsed current content
	 * @param array<string, mixed> $crmKeys  keys to merge in
	 */
	private function writeBackMetaIds(Folder $folder, array $meta, array $crmKeys): void {
		try {
			if (!$folder->nodeExists(self::META_FILENAME)) {
				return;
			}
			$file = $folder->get(self::META_FILENAME);
			$merged = array_merge($meta, array_filter($crmKeys, static fn ($v) => $v !== null));
			$json = json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
			if ($json === false) {
				return;
			}
			$file->putContent($json . "\n");
			$this->logger->debug('CaseAdoptionService: CRM ids written to ' . $folder->getPath() . '/' . self::META_FILENAME);
		} catch (\Throwable $e) {
			// Non-fatal: the CRM link is already created in the database.
			$this->logger->warning(
				'CaseAdoptionService: could not write CRM ids to .case_meta.json: ' . $e->getMessage(),
				['exception' => $e],
			);
		}
	}

	/**
	 * Find the Deck card whose title equals the folder name on the configured
	 * client-project boards. Returns ['cardId' => int, 'boardId' => int] or null.
	 *
	 * Queries the Deck tables through the QueryBuilder (no dependency on Deck's
	 * internal services, so it keeps working across Deck versions).
	 */
	private function findDeckCardByTitle(string $title): ?array {
		$boardIds = $this->getProjectBoardIds();
		if ($boardIds === []) {
			return null;
		}
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->select('c.id')->addSelect('s.board_id')
				->from('deck_cards', 'c')
				->innerJoin('c', 'deck_stacks', 's', $qb->expr()->eq('s.id', 'c.stack_id'))
				->where($qb->expr()->in('s.board_id', $qb->createNamedParameter($boardIds, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($qb->expr()->eq('c.title', $qb->createNamedParameter($title)))
				->andWhere($qb->expr()->eq('c.archived', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
				->setMaxResults(1);
			$res = $qb->executeQuery();
			$row = $res->fetch();
			$res->closeCursor();
			if ($row === false) {
				return null;
			}
			return [
				'cardId'  => (int)($row['id'] ?? 0),
				'boardId' => (int)($row['board_id'] ?? 0),
			];
		} catch (\Throwable $e) {
			// Deck app not installed (or schema changed) — the project is still adopted.
			$this->logger->debug('CaseAdoptionService: Deck lookup failed: ' . $e->getMessage());
			return null;
		}
	}

	/** @return int[] */
	private function getProjectBoardIds(): array {
		$raw = (string)$this->appConfig->getValueString(
			Application::APP_ID, 'deck_project_board_ids', '22,12,13,23',
		);
		$ids = [];
		foreach (explode(',', $raw) as $part) {
			$part = trim($part);
			if ($part !== '' && ctype_digit($part) && (int)$part > 0) {
				$ids[] = (int)$part;
			}
		}
		return array_values(array_unique($ids));
	}
}
