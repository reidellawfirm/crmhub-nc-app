<?php

declare(strict_types=1);

namespace OCA\ReidelCrm\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * V0015 — Mail activity deduplication key.
 *
 * reidel_activity_log.dedupe_key VARCHAR(128) NULL (+ index)
 *
 * Mail listeners key off the RFC 5322 Message-ID so the same message cannot
 * be logged twice — e.g. when NewMessagesSynchronized fires again, or when
 * both MessageSentEvent and the Sent-mailbox sync see the same email.
 * Non-mail activities leave the column NULL.
 */
class Version0015Date20261225050000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('reidel_activity_log')) {
			return null;
		}
		$table = $schema->getTable('reidel_activity_log');
		$changed = false;

		if (!$table->hasColumn('dedupe_key')) {
			$table->addColumn('dedupe_key', Types::STRING, [
				'notnull' => false,
				'length'  => 128,
				'default' => null,
			]);
			$changed = true;
		}
		if (!$table->hasIndex('reidel_al_dedupe')) {
			$table->addIndex(['dedupe_key'], 'reidel_al_dedupe');
			$changed = true;
		}

		return $changed ? $schema : null;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$output->info('V0015: activity_log.dedupe_key added.');
	}
}
