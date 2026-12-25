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
 * V0011 — Case adoption from Windmill's .case_meta.json.
 *
 * New columns:
 *   reidel_contacts_cache.submission_id  VARCHAR(255) NULL  (Tally submission key)
 *   reidel_projects.submission_id        VARCHAR(255) NULL  (same key, idempotency)
 *   reidel_projects.folder_name          VARCHAR(255) NULL  (e.g. 2026Ell0010)
 *
 * Indexes on submission_id so the adoption sweep can skip already-linked cases.
 *
 * postSchemaChange() also purges the retired onboarding_* app config keys
 * (the generic-matter onboarding workflow was removed in 0.4.0).
 */
class Version0011Date20261225010000 extends SimpleMigrationStep {

	private const ONBOARDING_KEYS = [
		'onboarding_enabled',
		'onboarding_project_template',
		'onboarding_project_type',
		'onboarding_auto_folder',
		'onboarding_deck_board',
	];

	public function __construct(private readonly IAppConfig $appConfig) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;

		if ($schema->hasTable('reidel_contacts_cache')) {
			$table = $schema->getTable('reidel_contacts_cache');
			if (!$table->hasColumn('submission_id')) {
				$table->addColumn('submission_id', Types::STRING, [
					'notnull' => false,
					'length'  => 255,
					'default' => null,
				]);
				$changed = true;
			}
			if (!$table->hasIndex('reidel_cc_submission')) {
				$table->addIndex(['submission_id'], 'reidel_cc_submission');
				$changed = true;
			}
		}

		if ($schema->hasTable('reidel_projects')) {
			$table = $schema->getTable('reidel_projects');
			if (!$table->hasColumn('submission_id')) {
				$table->addColumn('submission_id', Types::STRING, [
					'notnull' => false,
					'length'  => 255,
					'default' => null,
				]);
				$changed = true;
			}
			if (!$table->hasColumn('folder_name')) {
				$table->addColumn('folder_name', Types::STRING, [
					'notnull' => false,
					'length'  => 255,
					'default' => null,
				]);
				$changed = true;
			}
			if (!$table->hasIndex('reidel_p_submission')) {
				$table->addIndex(['submission_id'], 'reidel_p_submission');
				$changed = true;
			}
		}

		return $changed ? $schema : null;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		foreach (self::ONBOARDING_KEYS as $key) {
			try {
				if (method_exists($this->appConfig, 'deleteKey')) {
					$this->appConfig->deleteKey('crmhub_nc_app', $key);
				} else {
					$this->appConfig->deleteAppValue('crmhub_nc_app', $key);
				}
			} catch (\Throwable) {
				// Key absent or API difference — non-fatal.
			}
		}
		$output->info('V0011: case-adoption columns added; retired onboarding keys purged.');
	}
}
