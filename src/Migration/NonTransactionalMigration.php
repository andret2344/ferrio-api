<?php

namespace App\Migration;

use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * The base of every hand-written migration. MySQL commits each CREATE/ALTER/DROP on its own, so a
 * transaction around a migration is an illusion: Doctrine finds it already committed and logs a
 * deprecation that a future doctrine/migrations turns into an error mid-deploy.
 *
 * `transactional: false` in doctrine_migrations.yaml does not cover this - it only shapes the
 * template of generated migrations, which then carry the same override themselves. Every migration
 * answers isTransactional() on its own, and AbstractMigration's answer is true.
 */
abstract class NonTransactionalMigration extends AbstractMigration
{
	#[Override]
	public function isTransactional(): bool
	{
		return false;
	}
}
