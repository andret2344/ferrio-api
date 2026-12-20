<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Every version of a tile's one merged description. Refers to the tile by a plain candidate_id with no
 * foreign key, like holiday_import_submission: tiles are deleted, the history stays.
 */
final class Version20261220120002 extends AbstractMigration
{
	#[Override]
	public function getDescription(): string
	{
		return 'Create holiday_import_description, the versions of the merged description of an import tile';
	}

	#[Override]
	public function up(Schema $schema): void
	{
		$this->addSql('CREATE TABLE holiday_import_description (
			id INT AUTO_INCREMENT NOT NULL,
			candidate_id INT NOT NULL,
			version INT NOT NULL,
			agent_account_id INT DEFAULT NULL,
			submission_id INT DEFAULT NULL,
			description_pl TEXT NOT NULL,
			name_en VARCHAR(255) NOT NULL,
			description_en TEXT NOT NULL,
			created_at DATETIME NOT NULL,
			UNIQUE INDEX uniq_description_candidate_version (candidate_id, version),
			INDEX idx_description_agent_created (agent_account_id, created_at),
			PRIMARY KEY(id),
			CONSTRAINT FK_DESCRIPTION_AGENT FOREIGN KEY (agent_account_id) REFERENCES agent_account (id)
		) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
	}

	#[Override]
	public function down(Schema $schema): void
	{
		$this->addSql('DROP TABLE holiday_import_description');
	}
}
