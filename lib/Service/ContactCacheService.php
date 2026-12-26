<?php

declare(strict_types=1);

namespace OCA\ReidelCrm\Service;

use OCA\ReidelCrm\Db\Contact;
use OCA\ReidelCrm\Db\ContactMapper;
use OCA\ReidelCrm\Db\CalendarLinkMapper;
use OCA\ReidelCrm\Db\NoteMapper;
use OCA\ReidelCrm\Db\ProjectMapper;
use OCA\ReidelCrm\Db\ActivityMapper;
use OCA\ReidelCrm\Exception\DuplicateEmailException;
use OCA\ReidelCrm\Exception\ValidationException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IServerContainer;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Reader as VObjectReader;

class ContactCacheService {

	public function __construct(
		private ContactMapper $contactMapper,
		private ProjectMapper $projectMapper,
		private NoteMapper $noteMapper,
		private CalendarLinkMapper $calendarLinkMapper,
		private NoteService $noteService,
		private ActivityMapper $activityMapper,
		private ActivityService $activity,
		private LoggerInterface $logger,
		private IServerContainer $serverContainer,
	) {
	}

	/**
	 * Upsert a contact_cache row from a vCard UID + raw vCard string.
	 * Used both by the API "Link vCard" endpoint and the CardUpdated listener.
	 *
	 * @param string|null $ownerUserId    NC user who should own the record (sets owner_id on INSERT).
	 * @param string|null $actorUserId    NC user who triggered this action (for the activity log).
	 * @param bool        $quiet          Bulk-import mode: skip the activity entry and the vCard-note
	 *                                    copy (the caller reports one summary instead).
	 * @param string|null $statusOnCreate Contact status to set when the row is first created
	 *                                    (e.g. 'inactive' for bulk-imported former clients).
	 */
	public function upsertFromVCard(
		string $vcardUid,
		string $vcardData,
		?string $addressbookUri = null,
		?string $ownerUserId = null,
		?string $actorUserId = null,
		bool $quiet = false,
		?string $statusOnCreate = null,
	): Contact {
		$parsed = $this->parseVCard($vcardData);

		$contact = $this->contactMapper->findOrNullByVcardUid($vcardUid);
		$isNew = $contact === null;
		if ($isNew) {
			$contact = new Contact();
			$contact->setVcardUid($vcardUid);
			$contact->setCreatedAt(time());
			// Set owner only on INSERT — do not overwrite an existing owner on update.
			if ($ownerUserId !== null) {
				$contact->setOwnerId($ownerUserId);
			}
			// Bulk import classifies imported contacts (e.g. 'inactive').
			if ($statusOnCreate !== null && $statusOnCreate !== '') {
				$contact->setStatus($statusOnCreate);
			}
		}
		if ($addressbookUri !== null) {
			$contact->setVcardAddressbookUri($addressbookUri);
		}
		$contact->setEmail($parsed['email'] !== '' ? $parsed['email'] : null);
		$contact->setFirstName($parsed['first_name']);
		$contact->setLastName($parsed['last_name']);
		$contact->setPhone($parsed['phone']);
		$contact->setOrganization($parsed['organization']);
		// Carry the Tally submission key from the vCard so the case-adoption sweep
		// can match this contact to its .case_meta.json even before it runs.
		if (!empty($parsed['submission_id']) && $contact->getSubmissionId() === null) {
			$contact->setSubmissionId($parsed['submission_id']);
		}
		// CATEGORIES → tags_json (e.g. ["Client","Business Sale"]).
		if (!empty($parsed['categories'])) {
			$contact->setTagsJson(json_encode(array_values(array_unique($parsed['categories']))));
		}
		// NOTE holds the intake notes + referral. A URL in the note becomes
		// origination_link; a plain word (Website / Referral / partner name)
		// becomes lead_source. Both only fill blank values, so a manual edit
		// in the CRM is never overwritten by a later CardDAV event.
		// Look in the NOTE first, then the raw vCard: if Windmill wrote the
		// referral line outside a folded NOTE it is still a plain text line here.
		// Strip the CRM-managed block from the raw vCard too: our own write
		// echoes back through CardUpdatedListener and must not be mistaken
		// for intake data (e.g. its Origination line).
		$intakeText = trim(((string)($parsed['note'] ?? '')) . "\n" . $this->stripCrmBlock($vcardData));
		if ($intakeText !== '') {
			$link = $this->extractOriginationLink($intakeText);
			if ($link !== null && ($contact->getOriginationLink() === null || $contact->getOriginationLink() === '')) {
				$contact->setOriginationLink($link);
			}
			$referral = $this->extractReferral($intakeText);
			if ($referral !== null
				&& filter_var($referral, FILTER_VALIDATE_URL) === false
				&& ($contact->getLeadSource() === null || $contact->getLeadSource() === '')) {
				$contact->setLeadSource($referral);
			}
		}
		$contact->setUpdatedAt(time());

		$saved = $isNew ? $this->contactMapper->insert($contact) : $this->contactMapper->update($contact);

		if ($quiet) {
			// Bulk import: one summary notification goes out from the caller
			// instead of hundreds of per-contact timeline entries.
			return $saved;
		}

		// Keep the full intake NOTE as a CRM note (deduplicated so repeated
		// CardUpdated events do not stack identical notes).
		if (!empty($parsed['note'])) {
			$this->ensureVcardNote($saved, $parsed['note'], $actorUserId);
		}

		$this->activity->log(
			contactCacheId: $saved->getId(),
			type: $isNew ? ActivityService::TYPE_CONTACT_CREATED : ActivityService::TYPE_VCARD_LINKED,
			summary: $isNew
				? sprintf('Contact created from vCard (%s)', $saved->getEmail() ?: $vcardUid)
				: sprintf('vCard updated (%s)', $saved->getEmail() ?: $vcardUid),
			metadata: ['vcard_uid' => $vcardUid, 'addressbook' => $addressbookUri],
			actorUserId: $actorUserId,
		);

		return $saved;
	}

	public function findBySubmissionId(string $submissionId): ?Contact {
		return $this->contactMapper->findBySubmissionId($submissionId);
	}

	public function findByEmail(string $email): ?Contact {
		$rows = $this->contactMapper->findByEmail($email);
		return $rows[0] ?? null;
	}

	public function findByVcardUidOrNull(string $uid): ?Contact {
		return $this->contactMapper->findOrNullByVcardUid($uid);
	}

	public function find(int $id): ?Contact {
		try {
			return $this->contactMapper->find($id);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Manually create a CRM contact (no vCard yet). The vcard_uid still must
	 * be unique; we generate a synthetic one prefixed `crm-` so a real vCard
	 * can later overwrite/link via upsertFromVCard().
	 *
	 * @throws ValidationException   on blank/invalid email or missing name fields.
	 * @throws DuplicateEmailException when the email is already used by another contact.
	 */
	public function createManual(array $data): Contact {
		// ── Validate before touching the DB ──────────────────────────────
		// When a vcardUid is provided (creation from NC Contacts integration),
		// email is optional — the vcardUid is the unique identifier.
		$providedVcardUid = trim((string)($data['vcardUid'] ?? ''));
		if ($providedVcardUid !== '') {
			$this->validateContactDataForVcard($data);
		} else {
			$this->validateContactData($data);
		}

		$contact = new Contact();
		// Use the provided vcardUid if given, otherwise generate a synthetic one.
		$contact->setVcardUid($providedVcardUid !== '' ? $providedVcardUid : 'crm-' . bin2hex(random_bytes(8)));
		$email = trim((string)($data['email'] ?? ''));
		$contact->setEmail($email !== '' ? $email : null);
		$contact->setFirstName(isset($data['firstName']) ? (trim($data['firstName']) ?: null) : null);
		$contact->setLastName(isset($data['lastName']) ? (trim($data['lastName']) ?: null) : null);
		$contact->setPhone($data['phone'] ?? null);
		$contact->setOrganization(isset($data['organization']) ? (trim($data['organization']) ?: null) : null);
		$contact->setOwnerId($data['ownerId'] ?? null);
		$contact->setStatus($data['status'] ?? 'active');
		$contact->setCreatedAt(time());
		$contact->setUpdatedAt(time());
		$saved = $this->contactMapper->insert($contact);

		$this->activity->log(
			contactCacheId: $saved->getId(),
			type: ActivityService::TYPE_CONTACT_CREATED,
			summary: sprintf('Contact created manually (%s)', $saved->getEmail() ?: 'unknown'),
		);

		// C3: Push a real vCard into NC Contacts / CardDAV so the contact
		// appears in the user's NC Contacts app immediately and edits there
		// will flow back via CardUpdatedListener.
		//
		// IMPORTANT: skip the push when a real NC Contacts vcardUid was supplied
		// by the caller — that vCard already exists in the CardDAV address book.
		// Pushing again would create a ghost duplicate card in NC Contacts.
		// Only push for pure CRM-originated contacts (vcardUid was generated by us).
		if ($providedVcardUid === '' && $saved->getOwnerId() !== null) {
			$this->pushToCardDav($saved);
		}

		return $saved;
	}

	/**
	 * @throws ValidationException   on blank/invalid email or missing name fields.
	 * @throws DuplicateEmailException when the proposed email is already in use by another contact.
	 */
	public function update(int $id, array $data, ?string $actorUserId = null): ?Contact {
		$contact = $this->find($id);
		if ($contact === null) {
			return null;
		}

		// ── Validate only when a validation-relevant field is being changed ──
		$validationFields = ['email', 'firstName', 'lastName', 'organization'];
		if (!empty(array_intersect(array_keys($data), $validationFields))) {
			// Merge the proposed changes with the existing contact state so we
			// can validate the FINAL result (not just the partial payload).
			$merged = [
				'email'        => array_key_exists('email', $data) ? $data['email'] : $contact->getEmail(),
				'firstName'    => array_key_exists('firstName', $data) ? $data['firstName'] : $contact->getFirstName(),
				'lastName'     => array_key_exists('lastName', $data) ? $data['lastName'] : $contact->getLastName(),
				'organization' => array_key_exists('organization', $data) ? $data['organization'] : $contact->getOrganization(),
			];
			// Pass $id so the uniqueness check ignores this row (allows saving
			// the same email back onto the same contact without a false duplicate).
			$this->validateContactData($merged, $id);
		}

		foreach (['email' => 'setEmail', 'firstName' => 'setFirstName', 'lastName' => 'setLastName',
			'phone' => 'setPhone', 'organization' => 'setOrganization',
			'ownerId' => 'setOwnerId', 'status' => 'setStatus',
			'leadSource' => 'setLeadSource', 'pipelineStage' => 'setPipelineStage',
			'formId' => 'setFormId', 'originationLink' => 'setOriginationLink'] as $key => $setter) {
			if (array_key_exists($key, $data)) {
				// Trim string fields before persisting.
				$val = is_string($data[$key]) ? trim($data[$key]) : $data[$key];
				$contact->$setter($val !== '' ? $val : null);
			}
		}
		$contact->setUpdatedAt(time());
		$updated = $this->contactMapper->update($contact);

		// Log the update so it appears in the CRM timeline and NC Activity bell.
		$name = trim(($updated->getFirstName() ?? '') . ' ' . ($updated->getLastName() ?? ''));
		$this->activity->log(
			contactCacheId: $updated->getId(),
			type: ActivityService::TYPE_CONTACT_UPDATED,
			summary: sprintf('Contact updated (%s)', $name ?: ($updated->getEmail() ?: 'unknown')),
			actorUserId: $actorUserId,
		);

		// ── Phase A1: Bidirectional sync ─────────────────────────────────
		// Push the updated fields back into the linked NC Contacts vCard so
		// the NC Contacts app stays in sync with CRM edits.
		// Loop safety: CardUpdatedListener calls upsertFromVCard() → contactMapper->update()
		// directly — it does NOT call this update() method — so no recursion.
		$this->updateCardDav($updated);

		return $updated;
	}

	public function delete(int $id): bool {
		$contact = $this->find($id);
		if ($contact === null) {
			return false;
		}

		// ── Log to the NC Activity stream BEFORE the cascade so the owner
		// sees "Contact deleted" in the header bell even though all CRM rows
		// (including the just-created log entry) are purged below.
		// The CRM timeline for this contact will no longer exist after delete;
		// the native NC Activity record is the permanent audit trail.
		$displayName = trim(
			($contact->getFirstName() ?? '') . ' ' . ($contact->getLastName() ?? '')
		) ?: ($contact->getEmail() ?: ('id=' . $id));
		$this->activity->log(
			contactCacheId: $id,
			type: ActivityService::TYPE_CONTACT_DELETED,
			summary: sprintf('Contact deleted (%s)', $displayName),
			metadata: ['email' => $contact->getEmail(), 'owner_id' => $contact->getOwnerId()],
		);

		// Cascade: remove owned projects (and their notes/activities), contact
		// notes, tasks and activity log entries so no orphaned rows remain.
		foreach ($this->projectMapper->findByContactId($id) as $project) {
			$this->projectMapper->delete($project);
		}
		// Use bulk delete methods instead of per-row loops for efficiency.
		$this->noteMapper->deleteByContactId($id);
		$this->calendarLinkMapper->deleteByContactId($id);
		$this->activityMapper->deleteByContactId($id);
		$this->contactMapper->delete($contact);

		// Delete the linked CardDAV/NC Contacts vCard last, once the CRM row is
		// gone. If the DAV backend dispatches CardDeletedEvent, CardDeletedListener
		// looks the UID up, finds nothing and no-ops — no re-entrant cascade.
		// The entity still carries vcard_uid / address book URI in memory.
		$this->deleteCardDav($contact);
		return true;
	}

	/**
	 * Remove the Nextcloud Contacts (CardDAV) vCard linked to a CRM contact
	 * without touching the CRM database row. Used by contact merge, where the
	 * losing record's vCard must disappear so CardDAV cannot resurrect it on
	 * the next CardUpdated/CardCreated event.
	 */
	/**
	 * Re-push the CRM block (status, intake, project list) into the linked
	 * Nextcloud Contacts vCard. Called after project create/update so the
	 * Contacts app reflects the new project immediately.
	 */
	public function refreshVCard(int $contactId): void {
		$contact = $this->find($contactId);
		if ($contact === null) {
			return;
		}
		$this->updateCardDav($contact);
	}

	public function detachLinkedVCard(Contact $contact): void {
		$this->deleteCardDav($contact);
	}

	/**
	 * Validate a contact data payload before create or update.
	 *
	 * Rules:
	 *   1. Email is required and must be a syntactically valid address.
	 *   2. At least one of firstName, lastName, or organization must be non-empty.
	 *   3. Email must be unique across all CRM contacts; when $currentId is given
	 *      (edit flow) the uniqueness check ignores that row so the same email
	 *      can be saved back onto the same contact without error.
	 *
	 * All values are trimmed before comparison.
	 *
	 * @param array    $data      Associative array with keys: email, firstName, lastName, organization.
	 * @param int|null $currentId The ID of the contact being edited, null for creates.
	 * @throws ValidationException   on blank email, invalid format, or missing name.
	 * @throws DuplicateEmailException when the email is already used by another contact.
	 */
	/**
	 * Validation for contacts created via NC Contacts integration (vcardUid known).
	 * Email is optional — the vcardUid uniquely identifies the contact.
	 * A name or organization is still required for usability.
	 */
	private function validateContactDataForVcard(array $data): void {
		$firstName    = trim((string)($data['firstName'] ?? ''));
		$lastName     = trim((string)($data['lastName'] ?? ''));
		$organization = trim((string)($data['organization'] ?? ''));
		$email        = trim((string)($data['email'] ?? ''));

		// Require at least one name-like field.
		if ($firstName === '' && $lastName === '' && $organization === '' && $email === '') {
			throw new ValidationException(
				'name',
				'Please provide at least an email, first name, last name, or organization.',
			);
		}

		// Validate email format only if non-empty.
		if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
			throw new ValidationException('email', sprintf('"%s" is not a valid email address.', $email));
		}
	}

	private function validateContactData(array $data, ?int $currentId = null): void {
		$email        = trim((string)($data['email'] ?? ''));
		$firstName    = trim((string)($data['firstName'] ?? ''));
		$lastName     = trim((string)($data['lastName'] ?? ''));
		$organization = trim((string)($data['organization'] ?? ''));

		// 1. Email is required on create. On edit it may be blank: a duplicated
		//    contact starts with email = NULL until the user supplies one.
		if ($email === '' && $currentId === null) {
			throw new ValidationException('email', 'Email address is required.');
		}

		// 2. Email format must be valid when present.
		if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
			throw new ValidationException('email', sprintf('"%s" is not a valid email address.', $email));
		}

		// 3. At least one name-like field must be non-empty.
		if ($firstName === '' && $lastName === '' && $organization === '') {
			throw new ValidationException(
				'name',
				'Please provide at least a first name, last name, or organization.',
			);
		}

		// 4. Email uniqueness — case-insensitive, excluding the current row on edit.
		//    Skipped for a blank email (nothing to collide on).
		if ($email !== '') {
			$duplicate = $this->contactMapper->findByEmailExcluding($email, $currentId);
			if ($duplicate !== null) {
				throw new DuplicateEmailException($email);
			}
		}
	}

	/**
	 * Parse a vCard string and extract the fields we cache.
	 * Falls back to a regex parser if Sabre\VObject is unavailable.
	 *
	 * @return array{email:string, first_name:?string, last_name:?string, phone:?string}
	 */
	public function parseVCard(string $vcard): array {
		$result = ['email' => '', 'first_name' => null, 'last_name' => null, 'phone' => null, 'organization' => null, 'submission_id' => null, 'note' => null, 'categories' => []];
		if (class_exists(VObjectReader::class)) {
			try {
				$card = VObjectReader::read($vcard);
				if (isset($card->EMAIL)) {
					$result['email'] = (string)$card->EMAIL;
				}
				if (isset($card->TEL)) {
					$result['phone'] = (string)$card->TEL;
				}
				if (isset($card->ORG)) {
					$parts = $card->ORG->getParts();
					$result['organization'] = ($parts[0] ?? '') ?: null;
				}
				$tallyProp = $card->{'X-TALLY-SUBMISSION-ID'} ?? null;
				if ($tallyProp !== null) {
					$tally = trim((string)$tallyProp);
					$result['submission_id'] = $tally !== '' ? $tally : null;
				}
				if (isset($card->NOTE)) {
					// The CRM writes its own managed block into NOTE (G9: surface CRM
					// fields in the Contacts app). Strip it so only the real intake
					// notes survive the round trip.
					$note = trim($this->stripCrmBlock((string)$card->NOTE));
					$result['note'] = $note !== '' ? $note : null;
				}
				if (isset($card->CATEGORIES)) {
					$rawCats = (string)$card->CATEGORIES;
					foreach (explode(',', $rawCats) as $cat) {
						$cat = trim($cat);
						if ($cat !== '') {
							$result['categories'][] = $cat;
						}
					}
				}
				if (isset($card->N)) {
					$parts = $card->N->getParts();
					$result['last_name'] = $parts[0] ?: null;
					$result['first_name'] = $parts[1] ?? null;
				} elseif (isset($card->FN)) {
					$fn = (string)$card->FN;
					$pieces = preg_split('/\s+/', trim($fn), 2);
					$result['first_name'] = $pieces[0] ?? null;
					$result['last_name'] = $pieces[1] ?? null;
				}
				return $result;
			} catch (\Throwable $e) {
				$this->logger->debug('VObject parse failed, falling back to regex: ' . $e->getMessage());
			}
		}
		// Minimal fallback parser
		if (preg_match('/^EMAIL[^:]*:(.+)$/mi', $vcard, $m)) {
			$result['email'] = trim($m[1]);
		}
		if (preg_match('/^TEL[^:]*:(.+)$/mi', $vcard, $m)) {
			$result['phone'] = trim($m[1]);
		}
		if (preg_match('/^ORG[^:]*:([^;\r\n]+)/mi', $vcard, $m)) {
			$org = trim($m[1]);
			$result['organization'] = $org !== '' ? $org : null;
		}
		if (preg_match('/^N[^:]*:([^;]*);([^;]*)/mi', $vcard, $m)) {
			$result['last_name'] = trim($m[1]) ?: null;
			$result['first_name'] = trim($m[2]) ?: null;
		}
		if (preg_match('/^X-TALLY-SUBMISSION-ID[^:]*:(.+)$/mi', $vcard, $m)) {
			$tally = trim($m[1]);
			$result['submission_id'] = $tally !== '' ? $tally : null;
		}
		if (preg_match('/^CATEGORIES[^:]*:(.+)$/mi', $vcard, $m)) {
			foreach (explode(',', $m[1]) as $cat) {
				$cat = trim($cat);
				if ($cat !== '') {
					$result['categories'][] = $cat;
				}
			}
		}
		// RFC 6350: a line beginning with space/tab continues the previous line.
		$unfolded = (string)preg_replace('/\r?\n[ \t]/', '', $vcard);
		if (preg_match('/^NOTE[^:]*:(.*)$/mi', $unfolded, $m)) {
			$note = trim(str_replace(['\n', '\,'], ["\n", ','], $m[1]));
			$note = trim($this->stripCrmBlock($note));
			$result['note'] = $note !== '' ? $note : null;
		}
		return $result;
	}

	/**
	 * Create a vCard in the owner's first CardDAV address book so the contact
	 * appears in NC Contacts and edits there flow back via CardUpdatedListener.
	 *
	 * Soft-depends on OCA\DAV: if the class is absent or the backend call fails
	 * we log a warning and carry on — the CRM contact already exists.
	 *
	 * Note: createCard() will fire CardCreatedEvent. CardCreatedListener checks
	 * findByVcardUidOrNull() first and skips the import if the row already
	 * exists, so there is no import loop.
	 */
	private function pushToCardDav(Contact $contact): void {
		if (!class_exists(\OCA\DAV\CardDAV\CardDavBackend::class)) {
			return;
		}
		$ownerId = $contact->getOwnerId();
		if ($ownerId === null) {
			return;
		}
		try {
			/** @var \OCA\DAV\CardDAV\CardDavBackend $backend */
			$backend = $this->serverContainer->get(\OCA\DAV\CardDAV\CardDavBackend::class);
			$books   = $backend->getAddressBooksForUser('principals/users/' . $ownerId);
			if (empty($books)) {
				$this->logger->debug(
					'ContactCacheService::pushToCardDav: no address books for ' . $ownerId,
				);
				return;
			}
			// Use the first personal address book (usually named 'contacts').
			$book    = $books[0];
			$uid     = $contact->getVcardUid();
			$cardUri = $uid . '.vcf';
			$vcard   = $this->buildVCard($contact, $uid);

			$backend->createCard((int)$book['id'], $cardUri, $vcard);

			// Record the address book URI so CardUpdatedListener can identify
			// future updates to this vCard.
			$contact->setVcardAddressbookUri((string)($book['uri'] ?? ''));
			$this->contactMapper->update($contact);
		} catch (\Throwable $e) {
			$this->logger->warning(
				'ContactCacheService::pushToCardDav failed: ' . $e->getMessage(),
				['exception' => $e, 'contact_id' => $contact->getId()],
			);
		}
	}

	/** Marker lines delimiting the CRM-managed block inside the vCard NOTE. */
	private const CRM_NOTE_START = '[Reidel CRM Hub]';
	private const CRM_NOTE_END   = '[/Reidel CRM Hub]';

	/**
	 * Remove the CRM-managed block from a vCard NOTE value.
	 * Used on import so the block never pollutes the real intake note.
	 */
	private function stripCrmBlock(string $note): string {
		$start = strpos($note, self::CRM_NOTE_START);
		if ($start === false) {
			return trim($note);
		}
		$end = strpos($note, self::CRM_NOTE_END, $start);
		if ($end === false) {
			return trim($note);
		}
		$end += strlen(self::CRM_NOTE_END);
		$before = rtrim(substr($note, 0, $start));
		$after  = ltrim(substr($note, $end));
		return trim($before . "\n" . $after);
	}

	/**
	 * The CRM-managed NOTE block written into the Contacts vCard so CRM fields
	 * are visible (and searchable) in the Nextcloud Contacts app.
	 */
	private function buildCrmBlock(Contact $contact): string {
		$lines = [self::CRM_NOTE_START];
		$add = static function (string $label, ?string $value) use (&$lines): void {
			$value = $value !== null ? trim($value) : '';
			if ($value !== '') {
				$lines[] = $label . ': ' . $value;
			}
		};
		$add('Status', $contact->getStatus());
		$add('Pipeline stage', $contact->getPipelineStage());
		$add('Lead source', $contact->getLeadSource());
		$add('Intake form', $contact->getFormId());
		$add('Submission', $contact->getSubmissionId());
		$add('Origination', $contact->getOriginationLink());

		try {
			$projects = $this->projectMapper->findByContactId($contact->getId());
		} catch (\Throwable $e) {
			$projects = [];
		}
		foreach ($projects as $project) {
			$bits = array_filter([
				$project->getProjectName(),
				$project->getProjectType(),
				$project->getStatus(),
			], static fn ($v) => $v !== null && trim((string)$v) !== '');
			if ($bits !== []) {
				$lines[] = 'Project: ' . implode(' — ', array_map('trim', $bits));
			}
		}

		$lines[] = self::CRM_NOTE_END;
		return implode("\n", $lines);
	}

	/**
	 * Merge the CRM fields into an EXISTING vCard, preserving what the Contacts
	 * app and Windmill wrote (intake NOTE text, CATEGORIES, X-TALLY-*, ...).
	 * Only CRM-owned values are replaced. Returns the new raw vCard, or null
	 * when Sabre VObject is unavailable (caller falls back to buildVCard).
	 */
	private function mergeCrmIntoVCard(string $existingVcard, Contact $contact, string $uid): ?string {
		if (!class_exists(VObjectReader::class)) {
			return null;
		}
		try {
			$card = VObjectReader::read($existingVcard);
		} catch (\Throwable $e) {
			$this->logger->debug('mergeCrmIntoVCard: parse failed: ' . $e->getMessage());
			return null;
		}
		if ($card === null) {
			return null;
		}

		$firstName = $contact->getFirstName() ?? '';
		$lastName  = $contact->getLastName() ?? '';
		$fn = trim($firstName . ' ' . $lastName);
		if ($fn === '') {
			$fn = $contact->getEmail() ?: 'Unknown';
		}

		$card->FN = $fn;
		$card->N  = [$lastName, $firstName, '', '', ''];

		// EMAIL / TEL: update the existing primary value in place. Never wipe
		// extra addresses the Contacts app or Windmill may have added.
		$this->setPrimaryMultiValue($card, 'EMAIL', $contact->getEmail(), ['TYPE' => 'INTERNET']);
		$this->setPrimaryMultiValue($card, 'TEL', $contact->getPhone(), ['TYPE' => 'CELL']);

		if (($org = $contact->getOrganization()) !== null && $org !== '') {
			$card->ORG = $org;
		}

		// NOTE: keep the real intake notes, replace only the CRM block.
		$existingNote = isset($card->NOTE) ? (string)$card->NOTE : '';
		$base  = trim($this->stripCrmBlock($existingNote));
		$block = $this->buildCrmBlock($contact);
		$card->NOTE = $base !== '' ? ($base . "\n\n" . $block) : $block;

		$serialized = $card->serialize();
		return is_string($serialized) && $serialized !== '' ? $serialized : null;
	}

	/**
	 * Set the FIRST occurrence of a multi-valued property (EMAIL/TEL) and add
	 * it when missing. Any additional values already on the card are kept.
	 */
	private function setPrimaryMultiValue($card, string $prop, ?string $value, array $parameters = []): void {
		if ($value === null || trim($value) === '') {
			return;
		}
		$value = trim($value);
		$existing = $card->select($prop);
		if ($existing !== []) {
			$first = $existing[0];
			if (strcasecmp(trim((string)$first), $value) === 0) {
				return;
			}
			$first->setValue($value);
			return;
		}
		$card->add($prop, $value, $parameters);
	}

	/** Escape a plain-text value for a vCard 3.0 TEXT property. */
	private function escapeVCardText(string $value): string {
		return strtr($value, [
			'\\' => '\\\\',
			';'  => '\\;',
			','  => '\\,',
			"\r\n" => '\\n',
			"\n" => '\\n',
			"\r" => '',
		]);
	}

	/**
	 * Fold a vCard content line at 75 octets (RFC 6350 §3.2) without
	 * splitting multibyte characters. Continuation lines start with a space.
	 */
	private function foldVCardLine(string $line): string {
		if (strlen($line) <= 75) {
			return $line;
		}
		$chars = preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [];
		$parts = [];
		$cur   = '';
		$max   = 75;
		foreach ($chars as $ch) {
			if (strlen($cur) + strlen($ch) > $max && $cur !== '') {
				$parts[] = $cur;
				$cur = '';
				$max = 74;
			}
			$cur .= $ch;
		}
		if ($cur !== '') {
			$parts[] = $cur;
		}
		return implode("\r\n ", $parts);
	}

	/**
	 * Build a minimal RFC 6350 v3 vCard string from a Contact entity.
	 * Uses CRLF line endings as required by the vCard spec.
	 */
	private function buildVCard(Contact $contact, string $uid): string {
		$firstName = $contact->getFirstName() ?? '';
		$lastName  = $contact->getLastName() ?? '';
		$fn = trim($firstName . ' ' . $lastName);
		if ($fn === '') {
			$fn = $contact->getEmail() ?: 'Unknown';
		}
		$lines = [
			'BEGIN:VCARD',
			'VERSION:3.0',
			'UID:' . $uid,
			'FN:' . $fn,
			'N:' . $lastName . ';' . $firstName . ';;;',
		];
		if (($email = $contact->getEmail()) !== null && $email !== '') {
			$lines[] = 'EMAIL;TYPE=INTERNET:' . $email;
		}
		if (($org = $contact->getOrganization()) !== null && $org !== '') {
			$lines[] = 'ORG:' . $org;
		}
		if (($phone = $contact->getPhone()) !== null && $phone !== '') {
			$lines[] = 'TEL;TYPE=CELL:' . $phone;
		}
		// G9: expose CRM-only fields to the Contacts app via a managed NOTE block.
		$lines[] = 'NOTE:' . $this->escapeVCardText($this->buildCrmBlock($contact));
		$lines[] = 'END:VCARD';
		// vCard spec requires CRLF line endings and folding at 75 octets.
		$folded = array_map(fn (string $l) => $this->foldVCardLine($l), $lines);
		return implode("\r\n", $folded) . "\r\n";
	}

	/**
	 * Phase A1: Push CRM contact field changes back into the linked NC Contacts vCard.
	 *
	 * Called after every contact update().  Loop-safe because CardUpdatedListener
	 * calls upsertFromVCard() → contactMapper->update() directly, never this method.
	 *
	 * Skips contacts without a CardDAV link (no vcard_addressbook_uri).
	 */
	private function updateCardDav(Contact $contact): void {
		if (!class_exists(\OCA\DAV\CardDAV\CardDavBackend::class)) {
			return;
		}
		$uid     = $contact->getVcardUid();
		$ownerId = $contact->getOwnerId();
		$abUri   = $contact->getVcardAddressbookUri();

		// No CardDAV link established yet.
		if ($ownerId === null || $abUri === null || $abUri === '') {
			return;
		}

		try {
			/** @var \OCA\DAV\CardDAV\CardDavBackend $backend */
			$backend = $this->serverContainer->get(\OCA\DAV\CardDAV\CardDavBackend::class);
			$books   = $backend->getAddressBooksForUser('principals/users/' . $ownerId);

			// Find the address book by URI; fall back to the first available book.
			$targetBook = null;
			foreach ($books as $book) {
				if (($book['uri'] ?? '') === $abUri) {
					$targetBook = $book;
					break;
				}
			}
			$targetBook ??= ($books[0] ?? null);
			if ($targetBook === null) {
				return;
			}

			$cardUri = $uid . '.vcf';
			$bookId  = (int)$targetBook['id'];

			// Update if the card already exists, otherwise create it.
			$existing = $backend->getCard($bookId, $cardUri);
			if ($existing !== false) {
				// MERGE into the existing card so Windmill/Contacts data (intake
				// NOTE text, CATEGORIES, X-TALLY-*) is preserved; only the CRM-
				// owned values and the managed NOTE block are replaced.
				$existingData = $existing['carddata'] ?? '';
				if (is_resource($existingData)) {
					$existingData = stream_get_contents($existingData);
				}
				$vcard = $this->mergeCrmIntoVCard((string)$existingData, $contact, $uid)
					?? $this->buildVCard($contact, $uid);
				$backend->updateCard($bookId, $cardUri, $vcard);
			} else {
				$backend->createCard($bookId, $cardUri, $this->buildVCard($contact, $uid));
				$contact->setVcardAddressbookUri((string)($targetBook['uri'] ?? ''));
				$this->contactMapper->update($contact);
			}
			$this->logger->debug('ContactCacheService: vCard updated for contact ' . $contact->getId());
		} catch (\Throwable $e) {
			$this->logger->warning(
				'ContactCacheService::updateCardDav failed: ' . $e->getMessage(),
				['exception' => $e, 'contact_id' => $contact->getId()],
			);
		}
	}

	/**
	 * Phase A4: Delete the NC Contacts (CardDAV) vCard that mirrors this CRM
	 * contact, so the NC Contacts app stays in sync when a CRM contact is removed.
	 *
	 * Run BEFORE the DB row is deleted so we still have vcard_uid / address-book URI.
	 *
	 * Loop safety: we call backend->deleteCard() directly rather than via any
	 * CardDavBackend event path.  If CardDeletedListener fires it will call
	 * findByVcardUidOrNull() → null (row already gone) → no-op.
	 */
	private function deleteCardDav(Contact $contact): void {
		if (!class_exists(\OCA\DAV\CardDAV\CardDavBackend::class)) {
			return;
		}
		$uid = $contact->getVcardUid();
		if (!$uid) {
			return;   // No UID — nothing to delete in DAV.
		}
		$abUri   = $contact->getVcardAddressbookUri();
		$ownerId = $contact->getOwnerId();
		if (!$abUri || !$ownerId) {
			return;   // Not linked to an address book, nothing to delete.
		}
		try {
			/** @var \OCA\DAV\CardDAV\CardDavBackend $backend */
			$backend = $this->serverContainer->get(\OCA\DAV\CardDAV\CardDavBackend::class);
			$book    = $backend->getAddressBooksByUri('principals/users/' . $ownerId, $abUri);
			if ($book === null) {
				return;
			}
			$backend->deleteCard((int)$book['id'], $uid . '.vcf');
		} catch (\Throwable $e) {
			// Non-fatal: log and continue.  The CRM DB row is deleted regardless.
			$this->logger->warning(
				sprintf('ContactCacheService::deleteCardDav failed for uid=%s: %s', $uid, $e->getMessage()),
				['exception' => $e],
			);
		}
	}
	/**
	 * RFC 6350 unfolding joins a folded continuation line onto the previous one
	 * with no separator, so labels like "Referral:" end up glued to the line
	 * above and a URL regex would swallow the following word. Re-insert a
	 * newline before each known intake marker so line-anchored patterns work.
	 */
	private function normalizeIntakeText(string $text): string {
		$normalized = preg_replace(
			'/(?<=\S)(Referral|Referred\s+by|Referrer|Source|Origination\s+link|Origination|How\s+did\s+you\s+hear)/i',
			"\n$1",
			$text,
		);
		return is_string($normalized) ? $normalized : $text;
	}

	/**
	 * Pull a URL out of the intake NOTE text — used to seed origination_link.
	 * Looks for an explicit link/source line first, then any bare URL.
	 */
	private function extractOriginationLink(string $note): ?string {
		$note = $this->normalizeIntakeText($note);
		// NOTE: '#' delimiter — the patterns contain 'https?://' and a '/' delimiter
		// would terminate the pattern early ("Unknown modifier '/'").
		$patterns = [
			'#^\s*(?:origination\s+link|link|url|website)\s*[:\-]\s*(https?://\S+)\s*$#mi',
			'#^\s*(?:referral|referred\s+by|referrer|source|origination)\s*[:\-]\s*(https?://\S+)\s*$#mi',
		];
		foreach ($patterns as $re) {
			if (preg_match($re, $note, $m)) {
				return mb_substr(trim($m[1]), 0, 512);
			}
		}
		if (preg_match('#(https?://[^\s"<>]+)#i', $note, $m)) {
			return mb_substr(trim($m[1]), 0, 512);
		}
		return null;
	}

	/**
	 * Pull a referral / origination value out of the intake NOTE text.
	 *
	 * Windmill writes the intake note as free text that includes a referral
	 * line. Handles the common shapes:
	 *   "Referral: John Smith"
	 *   "Referred by: Website"
	 *   "Source: Partner"
	 *   "How did you hear about us? - Google"
	 * Returns the value (trimmed, max 100 chars) or null when no marker exists.
	 */
	private function extractReferral(string $note): ?string {
		$note = $this->normalizeIntakeText($note);
		$patterns = [
			'/^\s*(?:referral|referred\s+by|referrer|source|origination)\s*[:\-]\s*(.+)$/mi',
			'/how\s+did\s+you\s+hear[^:\n]*[:\-]\s*(.+)$/mi',
		];
		foreach ($patterns as $re) {
			if (preg_match($re, $note, $m)) {
				$value = trim(preg_replace('/\s+/', ' ', $m[1]));
				if ($value !== '') {
					return mb_substr($value, 0, 100);
				}
			}
		}
		return null;
	}

	/**
	 * Store the vCard NOTE as a CRM note on the contact. Skips when an
	 * identical note already exists so CardUpdated events do not stack copies.
	 */
	private function ensureVcardNote(Contact $contact, string $note, ?string $actorUserId): void {
		try {
			foreach ($this->noteMapper->findByContactId($contact->getId()) as $existing) {
				if (trim($existing->getContent()) === trim($note)) {
					return;
				}
			}
			$this->noteService->create(
				contactId: $contact->getId(),
				projectId: null,
				authorUserId: $actorUserId ?? $contact->getOwnerId() ?? 'system',
				content: $note,
			);
		} catch (\Throwable $e) {
			$this->logger->debug('ensureVcardNote failed: ' . $e->getMessage());
		}
	}
}
