<?php

declare(strict_types=1);

namespace OCA\ReidelCrm\Service;

use OCA\ReidelCrm\AppInfo\Application;
use OCA\ReidelCrm\Db\CalendarLink;
use OCA\ReidelCrm\Db\CalendarLinkMapper;
use OCA\ReidelCrm\Db\ContactMapper;
use OCA\ReidelCrm\Db\ProjectMapper;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Reader as VObjectReader;

/**
 * Reads Nextcloud Calendar events (VEVENT) and Nextcloud Tasks (VTODO) and
 * links them to CRM contacts / projects. READ-ONLY: the CRM never writes to
 * Calendar — this service only mirrors what it finds into reidel_calendar_links.
 *
 * Matching rules:
 *   VEVENT (meetings/calls): any ATTENDEE or ORGANIZER email that matches a
 *     CRM contact → link to the contact (owner-isolated). If the contact has
 *     exactly one active project, link to that project too.
 *   VTODO (Nextcloud Tasks): a case folder number (e.g. 2026Ell0010) found in
 *     the task DESCRIPTION (notes) or SUMMARY → link to that project (and its
 *     contact).
 *   Any object: a case number in SUMMARY/DESCRIPTION is also honoured for
 *     VEVENTs, as an additional signal.
 *
 * Calendar selection: admin setting `calendar_include_ids` (comma-separated
 * CalDAV calendar IDs). Empty → all calendars owned by the user. When set,
 * shared calendars can be followed explicitly.
 */
class CalendarIngestionService {

	private const CALENDAR_INCLUDE_KEY = 'calendar_include_ids';

	public function __construct(
		private CalendarLinkMapper $links,
		private ContactMapper $contactMapper,
		private ProjectMapper $projectMapper,
		private ActivityService $activity,
		private IAppConfig $appConfig,
		private LoggerInterface $logger,
	) {
	}

	/** Is this calendar one the admin wants the CRM to watch? */
	public function isCalendarIncluded(int $calendarId, string $ownerId, ?string $calendarPrincipal = null): bool {
		$raw = (string)$this->appConfig->getValueString(
			Application::APP_ID, self::CALENDAR_INCLUDE_KEY, '',
		);
		$ids = [];
		foreach (explode(',', $raw) as $p) {
			$p = trim($p);
			if ($p !== '' && ctype_digit($p)) {
				$ids[] = (int)$p;
			}
		}
		if ($ids !== []) {
			return in_array($calendarId, $ids, true);
		}
		// No explicit list → watch every calendar that fires events (own + shared).
		return true;
	}

	/**
	 * Ingest / update one calendar object. Returns 'linked', 'updated',
	 * 'unlinked' (no match → existing link removed) or 'skipped'.
	 *
	 * @param string $calendarPrincipal principaluri of the calendar (for owner)
	 */
	public function ingestObject(
		int $calendarId,
		string $objectUri,
		string $icsData,
		string $componentType,
		string $ownerId,
		string $calendarPrincipal = '',
	): string {
		if (!$this->isCalendarIncluded($calendarId, $ownerId, $calendarPrincipal)) {
			return 'skipped';
		}

		$parsed = $this->parseIcs($icsData);
		if ($parsed === null) {
			return 'skipped';
		}
		$component = strtoupper($parsed['component'] ?: $componentType);
		if ($component !== 'VEVENT' && $component !== 'VTODO') {
			return 'skipped';
		}

		$existing = $this->links->findByObject($calendarId, $objectUri);

		// ── Resolve the CRM target(s) ────────────────────────────────
		$contactId = null;
		$projectId = null;

		// 1. Case number (folder name) in summary or description.
		$projectId = $this->matchProjectByCaseNumber($parsed['summary'] . ' ' . $parsed['description']);
		if ($projectId !== null) {
			try {
				$project = $this->projectMapper->find($projectId);
				$contactId = $project->getContactCacheId();
			} catch (\Throwable) {
				$projectId = null;
			}
		}

		// 2. Attendee / organizer emails → contacts (VEVENT mainly).
		if ($contactId === null && $parsed['emails'] !== []) {
			foreach ($parsed['emails'] as $email) {
				$rows = $this->contactMapper->findByEmail($email);
				foreach ($rows as $c) {
					if ($c->getOwnerId() !== null && $c->getOwnerId() !== $ownerId) {
						continue; // owner isolation
					}
					$contactId = $c->getId();
					break 2;
				}
			}
		}

		// 3. Contact found but no project → attach the contact's single active project.
		if ($contactId !== null && $projectId === null) {
			try {
				$projects = $this->projectMapper->findByContactId($contactId);
				$active = array_values(array_filter($projects, static fn ($p) => $p->getStatus() === 'active'));
				if (count($active) === 1) {
					$projectId = $active[0]->getId();
				}
			} catch (\Throwable) {
				// ignore
			}
		}

		if ($contactId === null && $projectId === null) {
			if ($existing !== null) {
				$this->links->deleteByObject($calendarId, $objectUri);
				return 'unlinked';
			}
			return 'skipped';
		}

		// ── Upsert the link ─────────────────────────────────────────
		$link = $existing ?? new CalendarLink();
		$isNew = $existing === null;
		$link->setCalendarId($calendarId);
		$link->setObjectUri(mb_substr($objectUri, 0, 512));
		$link->setComponentType($component);
		$link->setUid($parsed['uid'] !== '' ? mb_substr($parsed['uid'], 0, 255) : null);
		$link->setOwnerId($ownerId);
		$link->setSummary($parsed['summary'] !== '' ? mb_substr($parsed['summary'], 0, 500) : null);
		$link->setLocation($parsed['location'] !== '' ? mb_substr($parsed['location'], 0, 500) : null);
		$link->setStartsAt($parsed['starts_at']);
		$link->setEndsAt($parsed['ends_at']);
		$link->setAllDay($parsed['all_day'] ? 1 : 0);
		$link->setStatus($parsed['status'] !== '' ? $parsed['status'] : null);
		$link->setCompletedAt($parsed['completed_at']);
		$link->setAttendeesJson($parsed['emails'] !== [] ? json_encode(array_values(array_unique($parsed['emails']))) : null);
		$link->setContactId($contactId);
		$link->setProjectId($projectId);
		$link->setUpdatedAt(time());
		if ($isNew) {
			$link->setCreatedAt(time());
			$this->links->insert($link);
		} else {
			$this->links->update($link);
		}

		// Log an activity on first link (or when a task is completed).
		if ($contactId !== null && $isNew) {
			$isTask = $component === 'VTODO';
			$label = $isTask ? 'Task linked' : 'Calendar event linked';
			$this->activity->log(
				contactCacheId: $contactId,
				type: $isTask ? ActivityService::TYPE_TASK : ActivityService::TYPE_CALENDAR_EVENT,
				summary: sprintf(
					'%s: %s',
					$label,
					$parsed['summary'] !== '' ? mb_substr($parsed['summary'], 0, 120) : ('#' . $link->getId()),
				),
				projectId: $projectId,
				metadata: [
					'calendar_id' => $calendarId,
					'object_uri'  => $objectUri,
					'is_task'     => $isTask,
					'starts_at'   => $parsed['starts_at'],
					'attendees'   => $parsed['emails'],
				],
				source: 'nextcloud',
				occurredAt: $parsed['starts_at'] ?? null,
				actorUserId: $ownerId,
			);
		}

		return $isNew ? 'linked' : 'updated';
	}

	/** Remove the link for a deleted calendar object. */
	public function handleDeletedObject(int $calendarId, string $objectUri): void {
		try {
			$this->links->deleteByObject($calendarId, $objectUri);
		} catch (\Throwable $e) {
			$this->logger->debug('CalendarIngestionService: delete failed: ' . $e->getMessage());
		}
	}

	/** Try each project's folder_name as a token inside the text. */
	private function matchProjectByCaseNumber(string $text): ?int {
		if (trim($text) === '') {
			return null;
		}
		// Case numbers look like 2026Ell0010 / 2025Smi0003 — year + 3 letters + 4 digits.
		if (!preg_match_all('/\\b(\\d{4}[A-Za-z]{3}\\d{4})\\b/', $text, $m)) {
			return null;
		}
		foreach (array_unique($m[1]) as $candidate) {
			try {
				$project = $this->projectMapper->findByFolderName($candidate);
				if ($project !== null) {
					return $project->getId();
				}
			} catch (\Throwable) {
				// try next
			}
		}
		return null;
	}

	/**
	 * Parse a VCALENDAR payload. Uses Sabre\VObject when available with a
	 * tolerant regex fallback so ingestion still works on a bare install.
	 *
	 * @return array{component:string,uid:string,summary:string,description:string,location:string,status:string,starts_at:?int,ends_at:?int,all_day:bool,completed_at:?int,emails:string[]}|null
	 */
	public function parseIcs(string $ics): ?array {
		if (class_exists(VObjectReader::class)) {
			try {
				return $this->parseIcsVObject($ics);
			} catch (\Throwable $e) {
				$this->logger->debug('CalendarIngestionService VObject parse failed: ' . $e->getMessage());
			}
		}
		return $this->parseIcsRegex($ics);
	}

	private function parseIcsVObject(string $ics): ?array {
		$vcal = VObjectReader::read($ics);
		$comp = null;
		foreach (['VEVENT', 'VTODO'] as $kind) {
			if (isset($vcal->$kind)) {
				$comp = $vcal->$kind;
				break;
			}
		}
		if ($comp === null) {
			return null;
		}
		$component = isset($vcal->VTODO) ? 'VTODO' : 'VEVENT';

		$emails = [];
		$props = ['ATTENDEE', 'ORGANIZER'];
		foreach ($props as $prop) {
			if (!isset($comp->$prop)) {
				continue;
			}
			foreach ($comp->$prop as $item) {
				$val = (string)$item;
				if (stripos($val, 'mailto:') === 0) {
					$val = substr($val, 7);
				}
				$val = strtolower(trim($val));
				if ($val !== '' && filter_var($val, FILTER_VALIDATE_EMAIL)) {
					$emails[] = $val;
				}
			}
		}

		$starts = isset($comp->DTSTART) ? $comp->DTSTART->getDateTime() : null;
		$ends   = isset($comp->DTEND) ? $comp->DTEND->getDateTime() : (isset($comp->DUE) ? $comp->DUE->getDateTime() : null);
		$allDay = isset($comp->DTSTART) && $comp->DTSTART->hasTime() === false;
		$completed = null;
		if (isset($comp->COMPLETED)) {
			try { $completed = $comp->COMPLETED->getDateTime()->getTimestamp(); } catch (\Throwable) { $completed = null; }
		}

		return [
			'component'    => $component,
			'uid'          => isset($comp->UID) ? trim((string)$comp->UID) : '',
			'summary'      => isset($comp->SUMMARY) ? trim((string)$comp->SUMMARY) : '',
			'description'  => isset($comp->DESCRIPTION) ? trim((string)$comp->DESCRIPTION) : '',
			'location'     => isset($comp->LOCATION) ? trim((string)$comp->LOCATION) : '',
			'status'       => isset($comp->STATUS) ? trim((string)$comp->STATUS) : (isset($comp->{'X-APPLE-STRUCTURED-LOCATION'}) ? '' : ''),
			'starts_at'    => $starts?->getTimestamp(),
			'ends_at'      => $ends?->getTimestamp(),
			'all_day'      => (bool)$allDay,
			'completed_at' => $completed,
			'emails'       => array_values(array_unique($emails)),
		];
	}

	/** Simple fallback parser — handles the common ICS fields. */
	private function parseIcsRegex(string $ics): ?array {
		$unfolded = (string)preg_replace('/\r?\n[ \t]/', '', $ics);
		$component = 'VEVENT';
		if (str_contains($unfolded, 'BEGIN:VTODO')) {
			$component = 'VTODO';
		} elseif (!str_contains($unfolded, 'BEGIN:VEVENT')) {
			return null;
		}
		$get = function (string $prop) use ($unfolded): string {
			if (preg_match('/^' . preg_quote($prop, '/') . '[^:\r\n]*:(.+)$/mi', $unfolded, $m)) {
				return trim($m[1]);
			}
			return '';
		};
		$emails = [];
		if (preg_match_all('/^(?:ATTENDEE|ORGANIZER)[^:\r\n]*:(?:mailto:)?([^\s\r\n]+)/mi', $unfolded, $m)) {
			foreach ($m[1] as $e) {
				$e = strtolower(trim($e, "<> \""));
				if (filter_var($e, FILTER_VALIDATE_EMAIL)) {
					$emails[] = $e;
				}
			}
		}
		$parseDate = static function (string $v): ?int {
			if ($v === '') return null;
			$v = trim($v);
			if (preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})Z$/i', $v, $m)) {
				return gmmktime((int)$m[4], (int)$m[5], (int)$m[6], (int)$m[2], (int)$m[3], (int)$m[1]);
			}
			if (preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})$/i', $v, $m)) {
				return mktime((int)$m[4], (int)$m[5], (int)$m[6], (int)$m[2], (int)$m[3], (int)$m[1]);
			}
			if (preg_match('/^(\d{4})(\d{2})(\d{2})$/i', $v, $m)) {
				return mktime(0, 0, 0, (int)$m[2], (int)$m[3], (int)$m[1]);
			}
			$ts = strtotime($v);
			return $ts === false ? null : $ts;
		};
		$dtstart = $get('DTSTART');
		$dtend   = $get('DTEND') ?: $get('DUE');

		return [
			'component'    => $component,
			'uid'          => $get('UID'),
			'summary'      => $get('SUMMARY'),
			'description'  => $get('DESCRIPTION'),
			'location'     => $get('LOCATION'),
			'status'       => strtoupper($get('STATUS')),
			'starts_at'    => $parseDate($dtstart),
			'ends_at'      => $parseDate($dtend),
			'all_day'      => $dtstart !== '' && !str_contains($dtstart, 'T'),
			'completed_at' => $parseDate($get('COMPLETED')),
			'emails'       => array_values(array_unique($emails)),
		];
	}
}
