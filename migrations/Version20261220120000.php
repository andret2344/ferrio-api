<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * What an agent can say about a proposed holiday besides its name and date: country, tags, a note to the
 * admin, a description in Polish and English, and its answer to a country conflict. All nullable, so the
 * release before this one runs on the new schema unchanged.
 */
final class Version20261220120000 extends AbstractMigration
{
	#[Override]
	public function getDescription(): string
	{
		return 'Add country, tags, note, descriptions and the conflict answer to holiday_import_submission';
	}

	#[Override]
	public function up(Schema $schema): void
	{
		$this->addSql('ALTER TABLE holiday_import_submission
			ADD country_code VARCHAR(2) DEFAULT NULL,
			ADD tags JSON DEFAULT NULL,
			ADD note VARCHAR(500) DEFAULT NULL,
			ADD description_pl TEXT DEFAULT NULL,
			ADD name_en VARCHAR(255) DEFAULT NULL,
			ADD description_en TEXT DEFAULT NULL,
			ADD conflict_resolution VARCHAR(8) DEFAULT NULL,
			ADD conflict_reason VARCHAR(1000) DEFAULT NULL,
			ADD conflict_with VARCHAR(300) DEFAULT NULL');
	}

	#[Override]
	public function down(Schema $schema): void
	{
		$this->addSql('ALTER TABLE holiday_import_submission
			DROP country_code, DROP tags, DROP note, DROP description_pl, DROP name_en, DROP description_en,
			DROP conflict_resolution, DROP conflict_reason, DROP conflict_with');
	}
}
