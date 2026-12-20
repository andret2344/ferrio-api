<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * The stored holidays a tile was declared a different holiday from (an agent's answer to a country
 * conflict), so the tile does not resolve itself against them.
 */
final class Version20261220120001 extends AbstractMigration
{
	#[Override]
	public function getDescription(): string
	{
		return 'Add distinct_from to holiday_import_candidate';
	}

	#[Override]
	public function up(Schema $schema): void
	{
		$this->addSql('ALTER TABLE holiday_import_candidate ADD distinct_from JSON DEFAULT NULL');
	}

	#[Override]
	public function down(Schema $schema): void
	{
		$this->addSql('ALTER TABLE holiday_import_candidate DROP distinct_from');
	}
}
