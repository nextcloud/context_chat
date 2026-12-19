<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ContextChat\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version005006000Date20261216141851 extends SimpleMigrationStep {
	/**
	 * @param IOutput $output
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array $options
	 * @return null|ISchemaWrapper
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('context_chat_index_errors')) {
			return null;
		}

		$table = $schema->createTable('context_chat_index_errors');
		$table->addColumn('id', Types::BIGINT, [
			'autoincrement' => true,
			'notnull' => true,
			'length' => 64,
		]);
		$table->addColumn('file_id', Types::BIGINT, [
			'notnull' => true,
			'length' => 64,
		]);
		$table->addColumn('storage_id', Types::BIGINT, [
			'notnull' => false,
			'length' => 64,
		]);
		$table->addColumn('root_id', Types::BIGINT, [
			'notnull' => false,
			'length' => 64,
		]);
		$table->addColumn('update', Types::BOOLEAN, [
			'notnull' => false,
		]);
		$table->addColumn('title', Types::STRING, [
			'notnull' => false,
			'length' => 4000,
		]);
		$table->addColumn('error', Types::TEXT, [
			'notnull' => true,
		]);
		$table->addColumn('created_at', Types::DATETIME, [
			'notnull' => true,
		]);
		$table->setPrimaryKey(['id'], 'cc_index_errors_id');
		$table->addIndex(['file_id'], 'cc_index_errors_file');
		$table->addIndex(['created_at'], 'cc_index_errors_time');

		return $schema;
	}
}
