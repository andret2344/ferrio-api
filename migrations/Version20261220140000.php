<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Agents' corrections of stored holidays: one row per request to POST /agent/corrections.
 */
final class Version20261220140000 extends AbstractMigration
{
	#[Override]
	public function getDescription(): string
	{
		return 'Create holiday_correction, the corrections agents send for stored holidays';
	}

	#[Override]
	public function up(Schema $schema): void
	{
		$this->addSql('CREATE TABLE holiday_correction (
			id INT AUTO_INCREMENT NOT NULL,
			agent_account_id INT NOT NULL,
			kind VARCHAR(8) NOT NULL,
			metadata_id INT NOT NULL,
			holiday_name VARCHAR(255) NOT NULL,
			source_url VARCHAR(2048) NOT NULL,
			reason LONGTEXT NOT NULL,
			verdict VARCHAR(8) NOT NULL,
			created_at DATETIME NOT NULL,
			replaced_at DATETIME DEFAULT NULL,
			replaced_by_id INT DEFAULT NULL,
			INDEX idx_correction_agent_created (agent_account_id, created_at),
			INDEX idx_correction_holiday (kind, metadata_id),
			INDEX IDX_DD6F99A9EA2D8EB5 (agent_account_id),
			PRIMARY KEY(id),
			CONSTRAINT FK_DD6F99A9EA2D8EB5 FOREIGN KEY (agent_account_id) REFERENCES agent_account (id)
		) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
	}

	#[Override]
	public function down(Schema $schema): void
	{
		$this->addSql('DROP TABLE holiday_correction');
	}
}
