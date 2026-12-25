<?php

declare(strict_types=1);

namespace OCA\ReidelCrm\Listener;

use OCA\ReidelCrm\AppInfo\Application;
use OCA\ReidelCrm\BackgroundJob\AdoptCaseJob;
use OCA\ReidelCrm\Db\Project;
use OCA\ReidelCrm\Db\ProjectMapper;
use OCA\ReidelCrm\Service\ActivityService;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\TagAssignedEvent;
use Psr\Log\LoggerInterface;

/**
 * Primary trigger for case adoption: when one of the client-project systemtags
 * is applied to a case folder, schedule AdoptCaseJob 15 minutes out.
 *
 * Why the delay: the Windmill intake applies the tags BEFORE it creates the
 * Deck card and the contact vCard, so running immediately would find no contact.
 * The delayed job retries with backoff if the contact still is not there.
 *
 * Only folders that
 *   - are a direct child of the configured Case_Files root, and
 *   - contain a .case_meta.json
 * are acted on, so applying the same tag anywhere else is a no-op.
 *
 * If the folder already has a CRM project and a DIFFERENT client-project tag is
 * applied, the project's type is updated in place and a `tag_changed` activity
 * entry is logged (no adoption job needed).
 *
 * Trigger tag names are configurable (`case_adoption_tags`); default is the
 * four client-project tags: Business Sale, Compliance Memo, FDD Review,
 * Franchise Exit.
 *
 * @template-implements IEventListener<TagAssignedEvent>
 */
class TagAssignedListener implements IEventListener {

	private const META_FILENAME = '.case_meta.json';

	/** Wait before the first adoption attempt (seconds). */
	public const DELAY_SECONDS = 900;

	public const DEFAULT_TAGS = 'Business Sale,Compliance Memo,FDD Review,Franchise Exit';

	public function __construct(
		private IAppConfig $appConfig,
		private IRootFolder $rootFolder,
		private ISystemTagManager $tagManager,
		private ProjectMapper $projectMapper,
		private IJobList $jobList,
		private ActivityService $activity,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof TagAssignedEvent) {
			return;
		}
		if ($event->getObjectType() !== 'files') {
			return;
		}
		try {
			$tagName = $this->matchTriggerTag($event->getTags());
			if ($tagName === null) {
				return;
			}
			foreach ($event->getObjectIds() as $objectId) {
				$this->maybeSchedule((string)$objectId, $tagName);
			}
		} catch (\Throwable $e) {
			$this->logger->warning(
				'TagAssignedListener: ' . $e->getMessage(),
				['exception' => $e],
			);
		}
	}

	/**
	 * Returns the (original-cased) name of the first tag in $tagIds that is one
	 * of the configured client-project trigger tags, or null.
	 *
	 * @param int[] $tagIds
	 */
	private function matchTriggerTag(array $tagIds): ?string {
		if ($tagIds === []) {
			return null;
		}
		$allowed = $this->getTriggerTagNames();
		if ($allowed === []) {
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
			Application::APP_ID, 'case_adoption_tags', self::DEFAULT_TAGS,
		);
		if (trim($raw) === '') {
			$raw = self::DEFAULT_TAGS;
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

	private function maybeSchedule(string $objectId, string $tagName): void {
		if ($objectId === '' || !ctype_digit($objectId)) {
			return;
		}
		$fileId = (int)$objectId;
		$caseFilesPath = trim((string)$this->appConfig->getValueString(
			Application::APP_ID, 'case_files_path', 'Law_Firm/Case_Files',
		), '/');
		if ($caseFilesPath === '') {
			$caseFilesPath = 'Law_Firm/Case_Files';
		}
		$prefix = $caseFilesPath . '/';

		try {
			$nodes = $this->rootFolder->getById($fileId);
		} catch (\Throwable $e) {
			return;
		}

		foreach ($nodes as $node) {
			if (!$node instanceof Folder) {
				continue;
			}
			// Owner from the internal path: /{uid}/files/...
			if (!preg_match('#^/([^/]+)/files/#', $node->getPath(), $m)) {
				continue;
			}
			$owner = $m[1];
			try {
				$userFolder = $this->rootFolder->getUserFolder($owner);
				$relative = ltrim((string)$userFolder->getRelativePath($node->getPath()), '/');
			} catch (\Throwable $e) {
				continue;
			}
			// Must be a direct child of the configured Case_Files root.
			if (!str_starts_with($relative, $prefix)) {
				continue;
			}
			$remainder = substr($relative, strlen($prefix));
			if ($remainder === '' || str_contains($remainder, '/')) {
				continue;
			}
			// Must carry the intake metadata file.
			try {
				if (!$node->nodeExists(self::META_FILENAME)) {
					continue;
				}
			} catch (\Throwable $e) {
				continue;
			}

			// Already adopted? A different trigger tag updates the project in
			// place; the same tag is a no-op (re-tag/re-sync from Windmill).
			try {
				$existing = $this->projectMapper->findByFolderNodeId($node->getId());
			} catch (\Throwable $e) {
				$existing = [];
			}
			if (!empty($existing)) {
				$this->handleRetag($existing[0], $tagName, $owner);
				continue;
			}

			$arg = ['folder_id' => $node->getId(), 'owner' => $owner, 'attempt' => 0];
			try {
				if ($this->jobList->has(AdoptCaseJob::class, $arg)) {
					return; // already queued by an earlier tag
				}
				$this->jobList->scheduleAfter(AdoptCaseJob::class, time() + self::DELAY_SECONDS, $arg);
				$this->logger->debug('TagAssignedListener: scheduled adoption for ' . $relative);
				return;
			} catch (\Throwable $e) {
				$this->logger->warning('TagAssignedListener: could not schedule adoption: ' . $e->getMessage());
			}
		}
	}

	/**
	 * The folder already has a CRM project: if the incoming trigger tag differs
	 * from the one recorded, update the project type in place and log a
	 * `tag_changed` activity entry. Same tag = no-op.
	 */
	private function handleRetag(Project $project, string $tagName, string $owner): void {
		$current = $project->getSystemTag();
		if ($current !== null && mb_strtolower($current) === mb_strtolower($tagName)) {
			return;
		}
		$previous = $current ?? $project->getProjectType();
		try {
			$project->setSystemTag($tagName);
			$project->setProjectType($tagName);
			$project->setUpdatedAt(time());
			$this->projectMapper->update($project);

			$this->activity->log(
				contactCacheId: $project->getContactCacheId(),
				type: ActivityService::TYPE_TAG_CHANGED,
				summary: sprintf('Project tag changed: %s → %s', $previous ?? '—', $tagName),
				projectId: $project->getId(),
				metadata: ['from' => $previous, 'to' => $tagName],
				source: 'nextcloud',
				actorUserId: $owner,
			);
		} catch (\Throwable $e) {
			$this->logger->warning(
				'TagAssignedListener: re-tag failed for project ' . $project->getId() . ': ' . $e->getMessage(),
				['exception' => $e],
			);
		}
	}
}
