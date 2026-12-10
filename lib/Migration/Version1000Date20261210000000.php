<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeFinanzen\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version1000Date20261210000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();

		if (!$schema->hasTable('lr_finbank')) {
			$table = $schema->createTable('lr_finbank');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('person_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('data_enc', Types::TEXT, ['notnull' => true]);
			$table->addColumn('iban_last4', Types::STRING, ['notnull' => true, 'length' => 4, 'default' => '']);
			$table->addColumn('updated_by', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('updated_at', Types::BIGINT, ['notnull' => true]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['person_id'], 'lr_finbank_person_uniq');
		}

		$expenses = $schema->getTable('lr_expenses');
		$expenses->changeColumn('expense_date', ['notnull' => false]);
		$expenses->changeColumn('amount', ['notnull' => false]);
		if (!$expenses->hasColumn('archive_file_id')) {
			$expenses->addColumn('archive_file_id', Types::BIGINT, ['notnull' => false]);
			$expenses->addColumn('archive_file_owner', Types::STRING, ['notnull' => false, 'length' => 64]);
			$expenses->addColumn('archive_file_name', Types::STRING, ['notnull' => false, 'length' => 255]);
			$expenses->addColumn('archived_at', Types::BIGINT, ['notnull' => false]);
		}
		return $schema;
	}
}
