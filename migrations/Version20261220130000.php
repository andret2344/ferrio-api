<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * The history of agent accounts: who created, rotated, disabled, enabled or re-limited each, and when.
 */
final class Version20261220130000 extends AbstractMigration
{
	#[Override]
	public function getDescription(): string
	{
		return 'Create agent_account_event, the history of changes to agent accounts';
	}

	#[Override]
	public function up(Schema $schema): void
	{
		$this->addSql('CREATE TABLE agent_account_event (
			id INT AUTO_INCREMENT NOT NULL,
			agent_account_id INT NOT NULL,
			action VARCHAR(16) NOT NULL,
			actor VARCHAR(180) DEFAULT NULL,
			details JSON DEFAULT NULL,
			created_at DATETIME NOT NULL,
			INDEX idx_agent_event_created (created_at),
			INDEX IDX_AGENT_EVENT_AGENT (agent_account_id),
			PRIMARY KEY(id),
			CONSTRAINT FK_AGENT_EVENT_AGENT FOREIGN KEY (agent_account_id) REFERENCES agent_account (id)
		) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
	}

	#[Override]
	public function down(Schema $schema): void
	{
		$this->addSql('DROP TABLE agent_account_event');
	}
}
