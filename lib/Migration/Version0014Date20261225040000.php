<?php

declare(strict_types=1);

namespace OCA\ReidelCrm\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * V0014 — Contact fields recovered from the intake flow.
 *
 * reidel_contacts_cache gains:
 *   form_id            VARCHAR(64)   Tally form the contact arrived through
 *   origination_link   VARCHAR(512)  where the contact came from (referral / source URL)
 *   last_activity_at   BIGINT        most recent activity timestamp (denormalised
 *                                    so contact lists can be sorted in SQL)
 *   tags_json          TEXT          JSON array of vCard CATEGORIES (e.g. ["Client","Business Sale"])
 *
 * postSchemaChange() backfills last_activity_at from the existing
 * reidel_activity_log rows so the column is usable immediately.
 */
class Version0014Date20261225040000 extends SimpleMigrationStep {

	private const COLUMNS = [
		'form_id' => 64,
		'origination_link' => 512,
	];

	public function __construct(private readonly IDBConnection $db) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('reidel_contacts_cache')) {
			return null;
		}
		$changed = false;
		$table = $schema->getTable('reidel_contacts_cache');

		foreach (self::COLUMNS as $column => $length) {
			if (!$table->hasColumn($column)) {
				$table->addColumn($column, Types::STRING, [
					'notnull' => false,
					'length'  => $length,
					'default' => null,
				]);
				$changed = true;
			}
		}

		if (!$table->hasColumn('last_activity_at')) {
			$table->addColumn('last_activity_at', Types::BIGINT, [
				'notnull' => false,
				'default' => null,
			]);
			$changed = true;
		}
		if (!$table->hasIndex('reidel_cc_last_activity')) {
			$table->addIndex(['last_activity_at'], 'reidel_cc_last_activity');
			$changed = true;
		}

		if (!$table->hasColumn('tags_json')) {
			$table->addColumn('tags_json', Types::TEXT, [
				'notnull' => false,
				'default' => null,
			]);
			$changed = true;
		}

		return $changed ? $schema : null;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('reidel_contacts_cache') || !$schema->hasTable('reidel_activity_log')) {
			return;
		}

		$backfilled = 0;
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->select('contact_cache_id')
				->selectAlias($qb->createFunction('MAX(occurred_at)'), 'last_at')
				->from('reidel_activity_log')
				->groupBy('contact_cache_id');
			$res = $qb->executeQuery();
			while ($row = $res->fetch()) {
				$contactId = (int)($row['contact_cache_id'] ?? 0);
				$lastAt = (int)($row['last_at'] ?? 0);
				if ($contactId <= 0 || $lastAt <= 0) {
					continue;
				}
				$upd = $this->db->getQueryBuilder();
				$upd->update('reidel_contacts_cache')
					->set('last_activity_at', $upd->createNamedParameter($lastAt, IQueryBuilder::PARAM_INT))
					->where($upd->expr()->eq('id', $upd->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
				$upd->executeStatement();
				$backfilled++;
			}
			$res->closeCursor();
		} catch (\Throwable $e) {
			$output->warning('V0014: last_activity_at backfill failed: ' . $e->getMessage());
		}

		$output->info(sprintf(
			'V0014: contact fields added; last_activity_at backfilled for %d contact(s).',
			$backfilled,
		));
	}
}
