<?php

declare(strict_types=1);

namespace OCA\ReidelCrm\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * V0009 — Remove the retired Groundhogg integration schema.
 *
 * Drops:
 *   reidel_contacts_cache: gh_contact_id, gh_optin_status, gh_tags_json,
 *                          gh_meta_json, gh_date_created, gh_last_synced
 *   reidel_contacts_cache: unique index reidel_cc_gh (covers gh_contact_id,
 *                          dropped first so MySQL is happy)
 *   reidel_sync_log:       whole table (Groundhogg sync audit only)
 *
 * Also purges the stale appconfig keys gh_base_url / gh_api_key in
 * postSchemaChange().
 *
 * Every step is guarded so the migration is safe on fresh installs (where
 * V0001 still creates the columns) and on instances that already removed
 * them.
 */
class Version0009Date20261224000000 extends SimpleMigrationStep {

	private const GH_COLUMNS = [
		'gh_contact_id',
		'gh_optin_status',
		'gh_tags_json',
		'gh_meta_json',
		'gh_date_created',
		'gh_last_synced',
	];

	public function __construct(private readonly IAppConfig $appConfig) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;

		if ($schema->hasTable('reidel_contacts_cache')) {
			$table = $schema->getTable('reidel_contacts_cache');

			// Drop the unique index first — dropping the column under it fails
			// on MySQL/MariaDB.
			if ($table->hasIndex('reidel_cc_gh')) {
				$table->dropIndex('reidel_cc_gh');
				$changed = true;
			}

			foreach (self::GH_COLUMNS as $column) {
				if ($table->hasColumn($column)) {
					$table->dropColumn($column);
					$changed = true;
				}
			}
		}

		if ($schema->hasTable('reidel_sync_log')) {
			$schema->dropTable('reidel_sync_log');
			$changed = true;
		}

		return $changed ? $schema : null;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		foreach (['gh_base_url', 'gh_api_key'] as $key) {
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
		$output->info('V0009: retired Groundhogg schema removed.');
	}
}
