<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Per-account correction limits; null means the default in AgentQuota.
 */
final class Version20261220140002 extends AbstractMigration
{
	#[Override]
	public function getDescription(): string
	{
		return 'Add correction limits to agent_account';
	}

	#[Override]
	public function up(Schema $schema): void
	{
		$this->addSql('ALTER TABLE agent_account ADD correction_limit INT DEFAULT NULL, ADD correction_pending_limit INT DEFAULT NULL');
	}

	#[Override]
	public function down(Schema $schema): void
	{
		$this->addSql('ALTER TABLE agent_account DROP correction_limit, DROP correction_pending_limit');
	}
}
