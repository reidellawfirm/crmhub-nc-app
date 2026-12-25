<?php

declare(strict_types=1);

namespace OCA\ReidelCrm\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * V0012 — Columns driven by the systemtag adoption trigger.
 *
 * reidel_projects gains:
 *   system_tag        VARCHAR(100)  the client-project systemtag that triggered
 *                                   adoption (Business Sale / Compliance Memo /
 *                                   FDD Review / Franchise Exit). Doubles as the
 *                                   project-type fallback when the meta file does
 *                                   not carry a `project` value.
 *   form_id           VARCHAR(64)   Tally form id from .case_meta.json
 *   intake_date       VARCHAR(64)   intake date string from .case_meta.json
 *   client_docs_link  VARCHAR(512)  read-only client docs share link
 *
 * The last three previously lived only in the adoption activity metadata, so
 * they were effectively lost to the project record.
 *
 * NOTE: submission_id / folder_name on reidel_projects and submission_id on
 * reidel_contacts_cache landed in V0011 (case adoption).
 */
class Version0012Date20261225020000 extends SimpleMigrationStep {

	private const PROJECT_COLUMNS = [
		'system_tag' => 100,
		'form_id' => 64,
		'intake_date' => 64,
		'client_docs_link' => 512,
	];

	private const APP_ID = 'crmhub_nc_app';

	public function __construct(private readonly IAppConfig $appConfig) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;

		if ($schema->hasTable('reidel_projects')) {
			$table = $schema->getTable('reidel_projects');
			foreach (self::PROJECT_COLUMNS as $column => $length) {
				if (!$table->hasColumn($column)) {
					$table->addColumn($column, Types::STRING, [
						'notnull' => false,
						'length'  => $length,
						'default' => null,
					]);
					$changed = true;
				}
			}
			if (!$table->hasIndex('reidel_p_system_tag')) {
				$table->addIndex(['system_tag'], 'reidel_p_system_tag');
				$changed = true;
			}
		}

		return $changed ? $schema : null;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		// Retire the old default email-archive subfolder. Windmill writes mail to
		// the case's Correspondence folder; the CRM used to default to Emails.
		try {
			$stored = $this->appConfig->getValueString(self::APP_ID, 'email_archive_subfolder', '');
			if (strcasecmp(trim($stored), 'Emails') === 0) {
				$this->appConfig->setValueString(self::APP_ID, 'email_archive_subfolder', 'Correspondence');
				$output->info('V0012: email_archive_subfolder migrated from Emails to Correspondence.');
			}
		} catch (\Throwable) {
			// Non-fatal: the code default is already Correspondence.
		}
		$output->info('V0012: systemtag adoption columns added to reidel_projects.');
	}
}
