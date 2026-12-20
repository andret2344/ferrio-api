<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * The changes inside each correction, with the admin's decision on each.
 */
final class Version20261220140001 extends AbstractMigration
{
	#[Override]
	public function getDescription(): string
	{
		return 'Create holiday_correction_item, the changes of a correction and their decisions';
	}

	#[Override]
	public function up(Schema $schema): void
	{
		$this->addSql('CREATE TABLE holiday_correction_item (
			id INT AUTO_INCREMENT NOT NULL,
			correction_id INT NOT NULL,
			field VARCHAR(16) NOT NULL,
			language_code VARCHAR(31) DEFAULT NULL,
			`before` JSON DEFAULT NULL,
			after JSON DEFAULT NULL,
			decision VARCHAR(8) DEFAULT NULL,
			decided_at DATETIME DEFAULT NULL,
			decided_by VARCHAR(180) DEFAULT NULL,
			reject_reason LONGTEXT DEFAULT NULL,
			INDEX idx_correction_item_lookup (field, language_code),
			INDEX IDX_885C318394AE086B (correction_id),
			PRIMARY KEY(id),
			CONSTRAINT FK_885C318394AE086B FOREIGN KEY (correction_id) REFERENCES holiday_correction (id) ON DELETE CASCADE
		) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
	}

	#[Override]
	public function down(Schema $schema): void
	{
		$this->addSql('DROP TABLE holiday_correction_item');
	}
}
