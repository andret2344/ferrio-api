<?php

namespace App\Tests\Trait;

use Doctrine\DBAL\Connection;
use LogicException;
use Pdo\Sqlite;
use Transliterator;

/**
 * Makes the SQLite test database compare text like production's `COLLATE utf8mb4_0900_ai_ci ... LIKE`
 * (HolidaySearch): case- and accent-insensitive, with "ł" folded to "l". Without it SQLite's own LIKE
 * folds only ASCII case, and "swieto" would never find "Święto" in a test although it does on MySQL.
 *
 * Registers the collation name (SQLite rejects an unknown one) and overrides SQLite's `like()`, which
 * is what its LIKE operator calls - with three arguments when the query has an ESCAPE clause. The
 * connection is shared for the whole run (DAMA), so the override stays for later tests too; it only
 * widens what LIKE matches, the same way MySQL already does.
 */
trait MysqlCollationTrait
{
	public const string MYSQL_COLLATION = 'utf8mb4_0900_ai_ci';

	protected static function emulateMysqlCollation(Connection $connection): void
	{
		$native = $connection->getNativeConnection();
		if (!$native instanceof Sqlite) {
			throw new LogicException('The collation emulation is for the SQLite test database only.');
		}
		$native->createCollation(self::MYSQL_COLLATION, function (string $left, string $right): int {
			return strcmp(self::mysqlFold($left), self::mysqlFold($right));
		});
		$native->createFunction('like', function (string $pattern, ?string $value, ?string $escape = null): ?bool {
			if ($value === null) {
				return null;
			}
			return preg_match(self::likeToRegex(self::mysqlFold($pattern), $escape), self::mysqlFold($value)) === 1;
		}, -1, Sqlite::DETERMINISTIC);
	}

	/**
	 * What utf8mb4_0900_ai_ci treats as equal: accents stripped, "ł" as "l", case folded. Kept apart from
	 * HolidaySearch::fold on purpose - this stands in for MySQL, not for the code under test.
	 */
	private static function mysqlFold(string $text): string
	{
		static $transliterator = null;
		$transliterator ??= Transliterator::create('NFD; [:Nonspacing Mark:] Remove; NFC; Lower()');
		return str_replace('ł', 'l', (string)$transliterator->transliterate(str_replace('Ł', 'L', $text)));
	}

	private static function likeToRegex(string $pattern, ?string $escape): string
	{
		$regex = '';
		$characters = mb_str_split($pattern);
		$count = count($characters);
		for ($index = 0; $index < $count; $index++) {
			$character = $characters[$index];
			if ($escape !== null && $character === $escape && $index + 1 < $count) {
				$index++;
				$regex .= preg_quote($characters[$index], '/');
			} else if ($character === '%') {
				$regex .= '.*';
			} else if ($character === '_') {
				$regex .= '.';
			} else {
				$regex .= preg_quote($character, '/');
			}
		}
		return sprintf('/^%s$/us', $regex);
	}
}
