<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ContextChat\Migration;

use Closure;
use Doctrine\DBAL\Platforms\OraclePlatform;
use OCP\DB\Exception;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version005005001Date20261220130000 extends SimpleMigrationStep {
	/**
	 * Drops the long-named queue tables after
	 * Version005005001Date20261220120000 recreated them under shorter names.
	 * Kept separate from the data copy so fresh installs, which never run
	 * postSchemaChange(), do not end up with the retired tables either.
	 */
	private const RENAMED_QUEUES = [
		'context_chat_action_queue' => 'cc_action_queue',
		'context_chat_content_queue' => 'cc_content_queue',
	];

	public function __construct(
		private IDBConnection $db,
	) {
	}

	/**
	 * @param IOutput $output
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array $options
	 * @return null|ISchemaWrapper
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$schemaChanged = false;

		foreach (self::RENAMED_QUEUES as $old => $new) {
			if ($schema->hasTable($old) && $schema->hasTable($new)) {
				$schema->dropTable($old);
				$schemaChanged = true;
			}
		}

		return $schemaChanged ? $schema : null;
	}

	/**
	 * @param IOutput $output
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array $options
	 * @return void
	 */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options) {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->getDatabasePlatform() instanceof OraclePlatform) {
			return;
		}
		$prefix = $this->db->getPrefix();
		foreach (self::RENAMED_QUEUES as $old => $new) {
			// the dropped table's trigger dies with it, its sequence does not
			try {
				$this->db->executeStatement("DROP SEQUENCE \"{$prefix}{$old}_SEQ\"");
			} catch (Exception) {
				// sequences longer than 30 chars could never exist on Oracle
			}
		}
	}
}
