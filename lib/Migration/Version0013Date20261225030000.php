<?php

declare(strict_types=1);

namespace OCA\ReidelCrm\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * V0013 — Drop the retired Phase 4/5 schema.
 *
 * Removes the parts that were created but never wired to anything:
 *   reidel_webhooks          (outbound webhook config — no dispatcher existed)
 *   reidel_automation_rules   (rule engine — AutomationEngine had no callers)
 *   reidel_audit_log          (audit trail — nothing ever wrote to it)
 *   reidel_activity_log.thread_id  (never written; removed from the entity too)
 *
 * Every step is guarded, so the migration is safe on fresh installs
 * (V0007 creates them) and on instances where they are already gone.
 */
class Version0013Date20261225030000 extends SimpleMigrationStep {

	private const DROP_TABLES = [
		'reidel_webhooks',
		'reidel_automation_rules',
		'reidel_audit_log',
	];

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;

		foreach (self::DROP_TABLES as $table) {
			if ($schema->hasTable($table)) {
				$schema->dropTable($table);
				$changed = true;
			}
		}

		if ($schema->hasTable('reidel_activity_log')) {
			$t = $schema->getTable('reidel_activity_log');
			if ($t->hasColumn('thread_id')) {
				$t->dropColumn('thread_id');
				$changed = true;
			}
		}

		return $changed ? $schema : null;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$output->info('V0013: retired webhook/automation/audit tables and thread_id column dropped.');
	}
}
