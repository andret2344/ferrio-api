<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\NonTransactionalMigration;
use Doctrine\DBAL\Schema\Schema;
use Override;

/**
 * VARCHAR(255) was too short for a long list of hardcoded dates. The old release reads and writes a JSON
 * column as text, so it keeps working during a deploy and after a rollback. Blank text is no JSON and
 * meant the same as NULL; any other text that is no JSON stops the migration with nothing lost.
 */
// destructive-migration: VARCHAR to JSON keeps every value and the old release works on it
final class Version20261227130000 extends NonTransactionalMigration
{
	#[Override]
	public function getDescription(): string
	{
		return 'Change floating_holiday_metadata.algorithm_args to JSON';
	}

	#[Override]
	public function up(Schema $schema): void
	{
		$this->addSql("UPDATE floating_holiday_metadata SET algorithm_args = NULL WHERE algorithm_args REGEXP '^[[:space:]]*$'");
		$this->addSql('ALTER TABLE floating_holiday_metadata MODIFY algorithm_args JSON DEFAULT NULL');
	}

	#[Override]
	public function down(Schema $schema): void
	{
		$this->addSql('ALTER TABLE floating_holiday_metadata MODIFY algorithm_args VARCHAR(255) DEFAULT NULL');
	}
}
