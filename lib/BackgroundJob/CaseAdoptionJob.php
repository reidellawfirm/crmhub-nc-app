<?php

declare(strict_types=1);

namespace OCA\ReidelCrm\BackgroundJob;

use OCA\ReidelCrm\AppInfo\Application;
use OCA\ReidelCrm\Service\CaseAdoptionService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;

/**
 * Periodic safety-net sweep that adopts Windmill-created case folders.
 *
 * DISABLED BY DEFAULT (case_adoption_enabled = 'no'). The primary trigger is
 * the systemtag listener (TagAssignedListener), which queues a one-shot
 * AdoptCaseJob 15 minutes after a client-project tag is applied to a case
 * folder. Enable this sweep (admin settings or
 *   occ config:app:set crmhub_nc_app case_adoption_enabled --value=yes)
 * as a daily reconciliation in case a tag event was ever missed.
 *
 * Idempotent: folders that already have a CRM project are skipped, and
 * folders whose contact has not arrived yet are retried on the next sweep.
 */
class CaseAdoptionJob extends TimedJob {

	/** Sweep interval in seconds (daily safety net). */
	private const INTERVAL = 86400;

	public function __construct(
		ITimeFactory $time,
		private CaseAdoptionService $adoption,
		private IAppConfig $appConfig,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(self::INTERVAL);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	protected function run(mixed $argument): void {
		if ($this->appConfig->getValueString(Application::APP_ID, 'case_adoption_enabled', 'no') !== 'yes') {
			$this->logger->debug('CaseAdoptionJob: disabled via config, skipping');
			return;
		}
		try {
			$stats = $this->adoption->scanAll();
			if ($stats['scanned'] > 0) {
				$this->logger->info(
					'CaseAdoptionJob: scanned {scanned}, adopted {adopted}, already {already}, awaiting contact {noContact}, errors {other}',
					$stats,
				);
			}
		} catch (\Throwable $e) {
			$this->logger->error('CaseAdoptionJob failed: ' . $e->getMessage(), ['exception' => $e]);
		}
	}
}
