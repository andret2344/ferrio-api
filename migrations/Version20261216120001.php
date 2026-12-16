<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

final class Version20261216120001 extends AbstractMigration
{
	#[Override]
	public function getDescription(): string
	{
		return 'Create holiday_import_submission, who handed the import page which holiday (agents and pastes)';
	}

	#[Override]
	public function up(Schema $schema): void
	{
		$this->addSql('CREATE TABLE holiday_import_submission (
			id INT AUTO_INCREMENT NOT NULL,
			candidate_id INT DEFAULT NULL,
			agent_account_id INT DEFAULT NULL,
			admin_user_id INT DEFAULT NULL,
			name VARCHAR(255) NOT NULL,
			day SMALLINT NOT NULL,
			month SMALLINT NOT NULL,
			source_url VARCHAR(2048) DEFAULT NULL,
			verdict VARCHAR(8) NOT NULL,
			created_at DATETIME NOT NULL,
			INDEX idx_submission_agent_created (agent_account_id, created_at),
			INDEX idx_submission_candidate (candidate_id),
			INDEX IDX_31A7C5ADEA2D8EB5 (agent_account_id),
			INDEX IDX_31A7C5AD6352511C (admin_user_id),
			PRIMARY KEY(id),
			CONSTRAINT FK_31A7C5ADEA2D8EB5 FOREIGN KEY (agent_account_id) REFERENCES agent_account (id),
			CONSTRAINT FK_31A7C5AD6352511C FOREIGN KEY (admin_user_id) REFERENCES admin_user (id) ON DELETE SET NULL
		) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
	}

	#[Override]
	public function down(Schema $schema): void
	{
		$this->addSql('DROP TABLE holiday_import_submission');
	}
}
