<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\NonTransactionalMigration;
use Doctrine\DBAL\Schema\Schema;
use Override;

/**
 * Rewrites the punctuation of stored descriptions to the plain marks new ones get from
 * App\Service\PlainPunctuation. The mapping is copied here, not read from that class: a migration
 * must keep doing what it did when it ran, whatever the class becomes. Data only, so the old release
 * reads the result as it is; there is no way back, and none is needed - the deploy dumps the
 * database before migrating.
 */
final class Version20261221120000 extends NonTransactionalMigration
{
	private const array REPLACEMENTS = [
		"\u{201E}" => '"',
		"\u{201D}" => '"',
		"\u{201C}" => '"',
		"\u{2019}" => "'",
		"\u{2018}" => "'",
		"\u{201A}" => "'",
		"\u{2013}" => '-',
		"\u{2014}" => '-',
		"\u{2012}" => '-',
		"\u{2015}" => '-',
		"\u{2212}" => '-',
		"\u{2026}" => '...',
	];

	#[Override]
	public function getDescription(): string
	{
		return 'Replace typographic quotes, dashes and ellipses in holiday descriptions with plain ones';
	}

	#[Override]
	public function up(Schema $schema): void
	{
		foreach (['fixed_holiday', 'floating_holiday'] as $table) {
			$expression = 'description';
			$parameters = [];
			foreach (self::REPLACEMENTS as $from => $to) {
				$expression = sprintf('REPLACE(%s, ?, ?)', $expression);
				$parameters[] = $from;
				$parameters[] = $to;
			}
			$this->addSql(
				sprintf('UPDATE %s SET description = %s WHERE description IS NOT NULL', $table, $expression),
				$parameters
			);
		}
	}

	#[Override]
	public function down(Schema $schema): void
	{
		// Nothing to undo: which mark a description used before is not kept anywhere.
	}
}
