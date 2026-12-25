<?php

declare(strict_types=1);

namespace OCA\ReidelCrm\Command;

use OCA\ReidelCrm\Service\CalendarIngestionService;
use OC\Core\Command\Base;
use OCP\IUserManager;
use OCP\IServerContainer;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Backfill: walk every user's CalDAV calendars and ingest their objects
 * (VEVENT + VTODO) so existing events/tasks show up in the CRM immediately.
 * After this, the CalendarObjectListener keeps links up to date in real time.
 */
class IngestCalendar extends Base {

	public function __construct(
		private CalendarIngestionService $ingestion,
		private IUserManager $userManager,
		private IServerContainer $serverContainer,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('crmhub_nc_app:ingest-calendar')
			->setDescription('Link existing Nextcloud Calendar events and Nextcloud Tasks to CRM contacts/projects');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		if (!class_exists(\OCA\DAV\CalDAV\CalDavBackend::class)) {
			$output->writeln('CalDAV backend not available — nothing to do.');
			return 0;
		}
		try {
			/** @var \OCA\DAV\CalDAV\CalDavBackend $backend */
			$backend = $this->serverContainer->get(\OCA\DAV\CalDAV\CalDavBackend::class);
		} catch (\Throwable $e) {
			$output->writeln('Could not resolve CalDAV backend: ' . $e->getMessage());
			return 1;
		}

		$stats = ['calendars' => 0, 'objects' => 0, 'linked' => 0, 'updated' => 0, 'skipped' => 0];

		$this->userManager->callForAllUsers(function ($user) use ($backend, $output, &$stats): void {
			$uid = $user->getUID();
			try {
				$calendars = $backend->getCalendarsForUser('principals/users/' . $uid);
			} catch (\Throwable $e) {
				$output->writeln('  skip user ' . $uid . ': ' . $e->getMessage());
				return;
			}
			foreach ($calendars as $calendar) {
				$calId = (int)($calendar['id'] ?? 0);
				if ($calId <= 0) {
					continue;
				}
				$stats['calendars']++;
				try {
					$objects = $backend->getCalendarObjects($calId);
				} catch (\Throwable $e) {
					continue;
				}
				foreach ($objects as $obj) {
					$uri = (string)($obj['uri'] ?? '');
					if ($uri === '') {
						continue;
					}
					$stats['objects']++;
					try {
						$full = $backend->getCalendarObject($calId, $uri);
						if ($full === null) {
							continue;
						}
						$ics = $full['calendardata'] ?? '';
						if (is_resource($ics)) {
							$ics = stream_get_contents($ics);
						}
						$result = $this->ingestion->ingestObject(
							$calId,
							$uri,
							(string)$ics,
							(string)($full['component'] ?? 'vevent'),
							$uid,
							(string)($calendar['principaluri'] ?? ''),
						);
						if (isset($stats[$result])) {
							$stats[$result]++;
						}
					} catch (\Throwable $e) {
						$output->writeln('  error ' . $uri . ': ' . $e->getMessage());
					}
				}
			}
		});

		$output->writeln(json_encode($stats, JSON_PRETTY_PRINT));
		return 0;
	}
}
