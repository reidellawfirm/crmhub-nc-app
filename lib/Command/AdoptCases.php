<?php

declare(strict_types=1);

namespace OCA\ReidelCrm\Command;

use OCA\ReidelCrm\Service\CaseAdoptionService;
use OC\Core\Command\Base;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class AdoptCases extends Base {

	public function __construct(private CaseAdoptionService $adoption) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('crmhub_nc_app:adopt-cases')
			->setDescription('Scan Case_Files for .case_meta.json and adopt any unlinked folders into the CRM');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$stats = $this->adoption->scanAll();
		$output->writeln(json_encode($stats, JSON_PRETTY_PRINT));
		return 0;
	}
}
