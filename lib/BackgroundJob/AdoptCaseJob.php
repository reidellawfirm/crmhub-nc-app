<?php

declare(strict_types=1);

namespace OCA\ReidelCrm\BackgroundJob;

use OCA\ReidelCrm\Service\CaseAdoptionService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;
use OCP\Files\IRootFolder;
use Psr\Log\LoggerInterface;

/**
 * One-shot adoption of a single case folder, scheduled by TagAssignedListener
 * when one of the client-project systemtags is applied.
 *
 * Windmill applies the tag BEFORE creating the Deck card and the contact vCard,
 * so a single attempt can find no contact yet. In that case the job re-schedules
 * itself with backoff (30 min, then 60 min) and then gives up — the periodic
 * sweep (when enabled) or the next tag assignment picks it up again.
 *
 * Argument: ['folder_id' => int, 'owner' => string, 'attempt' => int]
 *
 * Extends QueuedJob so the job row is removed from the job list as it starts;
 * re-scheduling happens with a different `attempt` value so IJobList::has()
 * dedupe does not block it.
 */
class AdoptCaseJob extends QueuedJob {

	/** Backoff delays (seconds) for retries after a missing contact. */
	private const BACKOFF = [1800, 3600];

	public function __construct(
		ITimeFactory $time,
		private CaseAdoptionService $adoption,
		private IRootFolder $rootFolder,
		private IJobList $jobList,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setAllowParallelRuns(false);
	}

	protected function run(mixed $argument): void {
		if (!is_array($argument)) {
			return;
		}
		$folderId = (int)($argument['folder_id'] ?? 0);
		$owner    = (string)($argument['owner'] ?? '');
		$attempt  = (int)($argument['attempt'] ?? 0);
		if ($folderId <= 0 || $owner === '') {
			return;
		}

		try {
			$nodes = $this->rootFolder->getById($folderId);
		} catch (\Throwable $e) {
			$this->logger->debug('AdoptCaseJob: folder lookup failed: ' . $e->getMessage());
			return;
		}

		$folder = null;
		foreach ($nodes as $node) {
			if ($node instanceof \OCP\Files\Folder) {
				$folder = $node;
				break;
			}
		}
		if ($folder === null) {
			return; // folder deleted or no longer accessible
		}

		try {
			$result = $this->adoption->adoptFolder($folder, $owner);
		} catch (\Throwable $e) {
			$this->logger->warning(
				'AdoptCaseJob: adoption failed for folder ' . $folderId . ': ' . $e->getMessage(),
				['exception' => $e],
			);
			return;
		}

		if ($result === 'no_contact') {
			if ($attempt < count(self::BACKOFF)) {
				$delay = self::BACKOFF[$attempt];
				$next  = ['folder_id' => $folderId, 'owner' => $owner, 'attempt' => $attempt + 1];
				try {
					if (!$this->jobList->has(self::class, $next)) {
						$this->jobList->scheduleAfter(self::class, time() + $delay, $next);
					}
				} catch (\Throwable $e) {
					$this->logger->warning('AdoptCaseJob: re-schedule failed: ' . $e->getMessage());
				}
			}
			return;
		}

		$this->logger->debug(
			'AdoptCaseJob: folder ' . $folderId . ' -> ' . $result . ' (attempt ' . $attempt . ')',
		);
	}
}
