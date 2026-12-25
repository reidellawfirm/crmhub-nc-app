<?php

declare(strict_types=1);

namespace OCA\ReidelCrm\Migration;

use Closure;
use Doctrine\DBAL\Types\Type as DbalType;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * V0010 — Step-2 defect fixes.
 *
 * Schema:
 *   D2: reidel_contacts_cache.email becomes nullable so the V0005 UNIQUE(email)
 *       index can hold several contacts without an email. Unique indexes treat
 *       NULLs as distinct (MySQL/MariaDB, PostgreSQL, SQLite), so contacts with
 *       no address stop colliding on ''. This is what broke duplicate().
 *   D6: reidel_tasks.contact_cache_id becomes BIGINT to match
 *       reidel_contacts_cache.id (was INTEGER).
 *
 * Data (postSchemaChange):
 *   D1: strip the internal /{userId}/files prefix from reidel_projects.folder_path.
 *       V0006 targeted the non-existent reidel_crm_projects table and therefore
 *       never ran.
 *   D2: convert leftover '' emails to NULL so they no longer block the unique index.
 */
class Version0010Date20261225000000 extends SimpleMigrationStep {

	public function __construct(private readonly IDBConnection $db) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;

		// ── D2: email nullable ─────────────────────────────────────────────
		if ($schema->hasTable('reidel_contacts_cache')) {
			$table = $schema->getTable('reidel_contacts_cache');
			if ($table->hasColumn('email')) {
				$table->modifyColumn('email', [
					'notnull' => false,
					'default' => null,
				]);
				$changed = true;
			}
		}

		// ── D6: task FK column matches contacts_cache.id (BIGINT) ──────────
		if ($schema->hasTable('reidel_tasks')) {
			$table = $schema->getTable('reidel_tasks');
			if ($table->hasColumn('contact_cache_id')) {
				// DBAL 3 (shipped with NC 34 and 35) requires a Type object here;
				// NC 35's OCP ITable wrapper passes a non-string type straight through.
				$table->modifyColumn('contact_cache_id', [
					'type' => DbalType::getType(Types::BIGINT),
				]);
				$changed = true;
			}
		}

		return $changed ? $schema : null;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$fixedPaths = $this->normalizeFolderPaths($schema);
		$nulledEmails = $this->nullOutBlankEmails($schema);

		$output->info(sprintf(
			'V0010: normalised %d folder_path row(s); converted %d blank email(s) to NULL.',
			$fixedPaths,
			$nulledEmails,
		));
	}

	/**
	 * D1 — remove the internal /{userId}/files mount prefix from stored project
	 * folder paths so the NC Files deep links (dir=/Documents/…) work.
	 */
	private function normalizeFolderPaths(ISchemaWrapper $schema): int {
		if (!$schema->hasTable('reidel_projects')) {
			return 0;
		}
		$fixed = 0;
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'folder_path')
			->from('reidel_projects')
			->where($qb->expr()->isNotNull('folder_path'));
		$result = $qb->executeQuery();

		while ($row = $result->fetch()) {
			$original = (string)$row['folder_path'];
			if (!preg_match('#^/[^/]+/files(?=/|$)#', $original)) {
				continue; // already clean
			}
			$cleaned = (string)preg_replace('#^/[^/]+/files(?=/|$)#', '', $original);
			if ($cleaned === '') {
				$cleaned = '/';
			}
			$upd = $this->db->getQueryBuilder();
			$upd->update('reidel_projects')
				->set('folder_path', $upd->createNamedParameter($cleaned))
				->where($upd->expr()->eq('id', $upd->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)));
			$upd->executeStatement();
			$fixed++;
		}
		$result->closeCursor();
		return $fixed;
	}

	/**
	 * D2 — blank emails become NULL so the UNIQUE(email) index only guards real
	 * addresses. At most one '' row can exist today, but vCard imports without an
	 * address would otherwise collide.
	 */
	private function nullOutBlankEmails(ISchemaWrapper $schema): int {
		if (!$schema->hasTable('reidel_contacts_cache')) {
			return 0;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update('reidel_contacts_cache')
			->set('email', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->where($qb->expr()->eq('email', $qb->createNamedParameter('')));
		return (int)$qb->executeStatement();
	}
}
