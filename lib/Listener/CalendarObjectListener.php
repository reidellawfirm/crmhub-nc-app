<?php

declare(strict_types=1);

namespace OCA\ReidelCrm\Listener;

use OCA\ReidelCrm\Service\CalendarIngestionService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * Feeds Nextcloud Calendar (VEVENT) and Nextcloud Tasks (VTODO) objects into
 * CalendarIngestionService whenever they are created, changed or deleted.
 *
 * Events (public OCP, since NC 32):
 *   OCP\Calendar\Events\CalendarObjectCreatedEvent
 *   OCP\Calendar\Events\CalendarObjectUpdatedEvent
 *   OCP\Calendar\Events\CalendarObjectDeletedEvent
 *
 * Both calendars and Tasks are CalDAV — Tasks items are VTODOs — so one
 * listener covers both. Read-only: nothing here writes to Calendar.
 *
 * The object row carries `calendardata` (the .ics), `component` (vevent/vtodo)
 * and `uri`; the calendar row carries `principaluri` (→ owner uid).
 *
 * @template-implements IEventListener<\OCP\Calendar\Events\AbstractCalendarObjectEvent>
 */
class CalendarObjectListener implements IEventListener {

	public function __construct(
		private CalendarIngestionService $ingestion,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		$isDeleted = class_exists(\OCP\Calendar\Events\CalendarObjectDeletedEvent::class)
			&& $event instanceof \OCP\Calendar\Events\CalendarObjectDeletedEvent;
		$isCreated = class_exists(\OCP\Calendar\Events\CalendarObjectCreatedEvent::class)
			&& $event instanceof \OCP\Calendar\Events\CalendarObjectCreatedEvent;
		$isUpdated = class_exists(\OCP\Calendar\Events\CalendarObjectUpdatedEvent::class)
			&& $event instanceof \OCP\Calendar\Events\CalendarObjectUpdatedEvent;
		if (!$isDeleted && !$isCreated && !$isUpdated) {
			return;
		}

		try {
			$calendarId  = (int)$event->getCalendarId();
			$calendarRow = (array)$event->getCalendarData();
			$objectRow   = (array)$event->getObjectData();

			$objectUri = (string)($objectRow['uri'] ?? '');
			if ($calendarId <= 0 || $objectUri === '') {
				return;
			}

			if ($isDeleted) {
				$this->ingestion->handleDeletedObject($calendarId, $objectUri);
				return;
			}

			$principal = (string)($calendarRow['principaluri'] ?? '');
			$ownerId   = $this->ownerFromPrincipal($principal);
			if ($ownerId === '') {
				return;
			}

			$ics = $objectRow['calendardata'] ?? '';
			if (is_resource($ics)) {
				$ics = stream_get_contents($ics);
			}
			$ics = (string)$ics;
			if ($ics === '') {
				return;
			}

			$this->ingestion->ingestObject(
				$calendarId,
				$objectUri,
				$ics,
				(string)($objectRow['component'] ?? 'vevent'),
				$ownerId,
				$principal,
			);
		} catch (\Throwable $e) {
			$this->logger->debug('CalendarObjectListener: ' . $e->getMessage(), ['exception' => $e]);
		}
	}

	/** Extract the user id from a principaluri like "principals/users/alice". */
	private function ownerFromPrincipal(string $principal): string {
		if (preg_match('#principals/users/([^/]+)#', $principal, $m)) {
			return $m[1];
		}
		return '';
	}
}
