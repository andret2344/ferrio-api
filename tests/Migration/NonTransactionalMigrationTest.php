<?php

namespace App\Tests\Migration;

use App\Migration\NonTransactionalMigration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class NonTransactionalMigrationTest extends TestCase
{
	public function testAMigrationExtendingItRunsOutsideATransaction(): void
	{
		$migration = new class($this->createStub(Connection::class), new NullLogger()) extends NonTransactionalMigration {
			public function up(Schema $schema): void
			{
			}
		};

		self::assertFalse($migration->isTransactional());
	}
}
