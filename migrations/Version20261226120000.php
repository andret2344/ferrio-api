<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\NonTransactionalMigration;
use Doctrine\DBAL\Schema\Schema;
use Override;

/**
 * The LLM behind an agent account (App\Enum\AgentLlm). The default covers the existing accounts and
 * the old release, which creates accounts without the column during a deploy.
 */
final class Version20261226120000 extends NonTransactionalMigration
{
	#[Override]
	public function getDescription(): string
	{
		return 'Add agent_account.llm, the LLM an agent runs on';
	}

	#[Override]
	public function up(Schema $schema): void
	{
		$this->addSql("ALTER TABLE agent_account ADD llm VARCHAR(16) DEFAULT 'other' NOT NULL");
	}

	#[Override]
	public function down(Schema $schema): void
	{
		$this->addSql('ALTER TABLE agent_account DROP llm');
	}
}
