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
 * V0016 — Calendar & Tasks are now READ-ONLY for the CRM.
 *
 * New table reidel_calendar_links: one row per Nextcloud Calendar (VEVENT) or
 * Tasks (VTODO) object the CRM has matched to a contact/project.
 *
 * Removed (CRM no longer writes calendar events nor keeps its own task table):
 *   reidel_projects.cal_event_uid  (pointer to the event the CRM used to create)
 *   reidel_tasks                    (CRM-owned task table — replaced by Nextcloud Tasks)
 *
 * postSchemaChange() purges the retired calendar-health config keys.
 */
class Version0016Date20261225060000 extends SimpleMigrationStep {

	private const CAL_ERROR_KEYS = [
		'cal_error_count',
		'cal_last_error',
		'cal_last_error_at',
		'cal_sync_enabled',
	];

	public function __construct(private readonly IAppConfig $appConfig) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;

		if (!$schema->hasTable('reidel_calendar_links')) {
			$t = $schema->createTable('reidel_calendar_links');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 8]);
			$t->addColumn('calendar_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('object_uri', Types::STRING, ['notnull' => true, 'length' => 512]);
			$t->addColumn('component_type', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'VEVENT']);
			$t->addColumn('uid', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('owner_id', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => '']);
			$t->addColumn('summary', Types::STRING, ['notnull' => false, 'length' => 500]);
			$t->addColumn('location', Types::STRING, ['notnull' => false, 'length' => 500]);
			$t->addColumn('starts_at', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('ends_at', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('all_day', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('status', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->addColumn('completed_at', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('attendees_json', Types::TEXT, ['notnull' => false]);
			$t->addColumn('contact_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('project_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);

			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['calendar_id', 'object_uri'], 'reidel_cl_cal_uri');
			$t->addIndex(['contact_id'], 'reidel_cl_contact');
			$t->addIndex(['project_id'], 'reidel_cl_project');
			$t->addIndex(['owner_id'], 'reidel_cl_owner');
			$t->addIndex(['starts_at'], 'reidel_cl_starts');
			$changed = true;
		}

		if ($schema->hasTable('reidel_projects')) {
			$t = $schema->getTable('reidel_projects');
			if ($t->hasColumn('cal_event_uid')) {
				$t->dropColumn('cal_event_uid');
				$changed = true;
			}
		}

		if ($schema->hasTable('reidel_tasks')) {
			$schema->dropTable('reidel_tasks');
			$changed = true;
		}

		return $changed ? $schema : null;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		foreach (self::CAL_ERROR_KEYS as $key) {
			try {
				if (method_exists($this->appConfig, 'deleteKey')) {
					$this->appConfig->deleteKey('crmhub_nc_app', $key);
				} else {
					$this->appConfig->deleteAppValue('crmhub_nc_app', $key);
				}
			} catch (\Throwable) {
				// absent / API difference — non-fatal
			}
		}
		$output->info('V0016: calendar link table created; reidel_tasks and cal_event_uid dropped.');
	}
}
