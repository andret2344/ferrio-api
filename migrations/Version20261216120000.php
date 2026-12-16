<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

final class Version20261216120000 extends AbstractMigration
{
	#[Override]
	public function getDescription(): string
	{
		return 'Create agent_account, the AI agents allowed to propose holidays through /agent';
	}

	#[Override]
	public function up(Schema $schema): void
	{
		$this->addSql('CREATE TABLE agent_account (
			id INT AUTO_INCREMENT NOT NULL,
			name VARCHAR(64) NOT NULL,
			token_hash VARCHAR(64) NOT NULL,
			submission_limit INT DEFAULT NULL,
			pending_limit INT DEFAULT NULL,
			created_at DATETIME NOT NULL,
			last_used_at DATETIME DEFAULT NULL,
			disabled_at DATETIME DEFAULT NULL,
			UNIQUE INDEX UNIQ_AF65340E5E237E06 (name),
			UNIQUE INDEX UNIQ_AF65340EB3BC57DA (token_hash),
			PRIMARY KEY(id)
		) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
	}

	#[Override]
	public function down(Schema $schema): void
	{
		$this->addSql('DROP TABLE agent_account');
	}
}
