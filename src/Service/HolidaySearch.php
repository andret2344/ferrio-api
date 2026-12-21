<?php

namespace App\Service;

use App\DTO\HolidaySearchResult;
use App\Entity\Language;
use App\Enum\Algorithm;
use App\Enum\HolidayKind;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Transliterator;

/**
 * The admin panel's holiday search: a fragment of a name or description in any language, or an id.
 *
 * Text is compared with `COLLATE utf8mb4_0900_ai_ci`, not the columns' own `utf8mb4_unicode_ci`:
 * both ignore case and accents, but only 0900_ai_ci also folds "ł" to "l", so "lodz" finds "Łódź".
 * The query is therefore native SQL - DQL has no COLLATE. This is a lookup ("where is that holiday?"),
 * not an identity check: HolidayNameMatcher answers "is this the same holiday?" and stays out of it.
 *
 * Fixed and floating ids are separate sequences, so an id search can return one holiday of each kind.
 */
class HolidaySearch
{
	public const int MIN_QUERY_LENGTH = 2;

	public const int MAX_QUERY_LENGTH = 100;

	private const string COLLATION = 'utf8mb4_0900_ai_ci';

	private const int SNIPPET_CONTEXT = 50;

	private const array MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August',
		'September', 'October', 'November', 'December'];

	private const int RANK_ID = 0;

	private const int RANK_POLISH_NAME = 1;

	private const int RANK_NAME = 2;

	private const int RANK_DESCRIPTION = 3;

	public function __construct(
		private readonly Connection $connection,
	)
	{
	}

	/**
	 * @param string|null $kind 'fixed' | 'floating' | null for both
	 * @param string|null $mature 'hide' | 'only' | null for both
	 * @return list<HolidaySearchResult> best match first: the id, the Polish name, another name, a description
	 */
	public function search(
		string  $query,
		int     $limit,
		?string $kind = null,
		?string $countryCode = null,
		?int    $tagId = null,
		?string $mature = null
	): array
	{
		$query = trim($query);
		if (mb_strlen($query) < self::MIN_QUERY_LENGTH && !ctype_digit($query)) {
			return [];
		}
		$query = mb_substr($query, 0, self::MAX_QUERY_LENGTH);

		$filters = ['country' => $countryCode, 'tag' => $tagId, 'mature' => $mature];
		$ranked = [];
		foreach (HolidayKind::values() as $holidayKind) {
			if ($kind !== null && $kind !== $holidayKind) {
				continue;
			}
			foreach ($this->matchingIds($holidayKind, $query, $limit, $filters) as $id => $rank) {
				$ranked[] = ['kind' => $holidayKind, 'id' => $id, 'rank' => $rank];
			}
		}
		usort($ranked, function (array $left, array $right): int {
			return [$left['rank'], $left['kind'], $left['id']] <=> [$right['rank'], $right['kind'], $right['id']];
		});
		$ranked = array_slice($ranked, 0, $limit);

		$results = [];
		foreach (HolidayKind::values() as $holidayKind) {
			$ids = [];
			foreach ($ranked as $entry) {
				if ($entry['kind'] === $holidayKind) {
					$ids[] = $entry['id'];
				}
			}
			foreach ($this->describe($holidayKind, $ids, $query) as $id => $result) {
				$results[$holidayKind . ':' . $id] = $result;
			}
		}
		$ordered = [];
		foreach ($ranked as $entry) {
			$key = $entry['kind'] . ':' . $entry['id'];
			if (isset($results[$key])) {
				$ordered[] = $results[$key];
			}
		}
		return $ordered;
	}

	/**
	 * Folds text the way `utf8mb4_0900_ai_ci` compares it: lower case, accents and "ł" gone. Used to find
	 * where in the matched text the query sits; the matching itself is MySQL's.
	 */
	public static function fold(string $text): string
	{
		static $transliterator = null;
		$transliterator ??= Transliterator::create('Any-Latin; Latin-ASCII; Lower()');
		$folded = $transliterator->transliterate($text);
		if ($folded === false) {
			return mb_strtolower($text);
		}
		return $folded;
	}

	/**
	 * @param array{country: string|null, tag: int|null, mature: string|null} $filters
	 * @return array<int, int> metadata id => rank
	 */
	private function matchingIds(string $kind, string $query, int $limit, array $filters): array
	{
		$params = [
			'q' => '%' . self::escapeLike($query) . '%',
			'pl' => Language::DEFAULT_CODE,
		];
		$types = [];
		[$filterSql, $filterParams, $filterTypes] = $this->filterSql($kind, $filters);
		$params += $filterParams;
		$types += $filterTypes;

		$like = sprintf("COLLATE %s LIKE :q ESCAPE '!'", self::COLLATION);
		$sql = sprintf(
			'SELECT h.metadata_id AS id,
				MIN(CASE
					WHEN h.language_code = :pl AND h.name %1$s THEN %4$d
					WHEN h.name %1$s THEN %5$d
					ELSE %6$d
				END) AS match_rank
			FROM %2$s_holiday h
			JOIN %2$s_holiday_metadata m ON m.id = h.metadata_id
			WHERE (h.name %1$s OR h.description %1$s)%3$s
			GROUP BY h.metadata_id
			ORDER BY match_rank, h.metadata_id
			LIMIT %7$d',
			$like,
			$kind,
			$filterSql,
			self::RANK_POLISH_NAME,
			self::RANK_NAME,
			self::RANK_DESCRIPTION,
			$limit
		);

		$ranks = [];
		foreach ($this->connection->fetchAllAssociative($sql, $params, $types) as $row) {
			$ranks[(int)$row['id']] = (int)$row['match_rank'];
		}

		if (ctype_digit($query)) {
			$idSql = sprintf('SELECT m.id FROM %s_holiday_metadata m WHERE m.id = :id%s', $kind, $filterSql);
			$id = $this->connection->fetchOne($idSql, ['id' => (int)$query] + $filterParams, $filterTypes);
			if ($id !== false) {
				$ranks[(int)$id] = self::RANK_ID;
			}
		}
		return $ranks;
	}

	/**
	 * @param array{country: string|null, tag: int|null, mature: string|null} $filters
	 * @return array{0: string, 1: array<string, mixed>, 2: array<string, mixed>} SQL, params, types
	 */
	private function filterSql(string $kind, array $filters): array
	{
		$sql = '';
		$params = [];
		if ($filters['country'] !== null) {
			$sql .= ' AND m.country_code = :country';
			$params['country'] = $filters['country'];
		}
		if ($filters['tag'] !== null) {
			$sql .= sprintf(' AND EXISTS (SELECT 1 FROM %s_holiday_metadata_category c WHERE c.metadata_id = m.id AND c.category_id = :tag)', $kind);
			$params['tag'] = $filters['tag'];
		}
		if ($filters['mature'] === 'hide') {
			$sql .= ' AND m.mature_content = :mature';
			$params['mature'] = 0;
		} else if ($filters['mature'] === 'only') {
			$sql .= ' AND m.mature_content = :mature';
			$params['mature'] = 1;
		}
		return [$sql, $params, []];
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, HolidaySearchResult>
	 */
	private function describe(string $kind, array $ids, string $query): array
	{
		if ($ids === []) {
			return [];
		}
		$translations = [];
		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT metadata_id, language_code, name, description FROM %s_holiday WHERE metadata_id IN (:ids)', $kind),
			['ids' => $ids],
			['ids' => ArrayParameterType::INTEGER]
		);
		foreach ($rows as $row) {
			$translations[(int)$row['metadata_id']][] = $row;
		}

		$dateColumns = 'm.day, m.month';
		if ($kind === HolidayKind::FLOATING->value) {
			$dateColumns = 'm.algorithm';
		}
		$metadataRows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT m.id, %s, m.country_code, c.english_name, m.mature_content
				FROM %s_holiday_metadata m
				LEFT JOIN country c ON c.iso_code = m.country_code
				WHERE m.id IN (:ids)',
				$dateColumns,
				$kind
			),
			['ids' => $ids],
			['ids' => ArrayParameterType::INTEGER]
		);

		$folded = self::fold($query);
		$results = [];
		foreach ($metadataRows as $row) {
			$id = (int)$row['id'];
			$rows = $translations[$id] ?? [];
			[$matchLanguage, $matchField, $snippet] = self::locateMatch($rows, $folded);
			$results[$id] = new HolidaySearchResult(
				$kind,
				$id,
				self::polishName($rows),
				self::when($kind, $row),
				$row['country_code'],
				$row['english_name'],
				(bool)$row['mature_content'],
				$matchLanguage,
				$matchField,
				$snippet
			);
		}
		return $results;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function when(string $kind, array $row): string
	{
		if ($kind === HolidayKind::FIXED->value) {
			return sprintf('%d %s', (int)$row['day'], self::MONTHS[(int)$row['month'] - 1]);
		}
		$algorithm = Algorithm::tryFrom((string)$row['algorithm']);
		if ($algorithm === null) {
			return (string)$row['algorithm'];
		}
		return $algorithm->label();
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 */
	private static function polishName(array $rows): string
	{
		foreach ($rows as $row) {
			if ($row['language_code'] === Language::DEFAULT_CODE) {
				return (string)$row['name'];
			}
		}
		return (string)($rows[0]['name'] ?? '');
	}

	/**
	 * Where the query sits, in the same order as the ranking: the Polish name needs no explanation,
	 * then another language's name, then a description (the Polish one first).
	 *
	 * @param list<array<string, mixed>> $rows
	 * @return array{0: string|null, 1: string|null, 2: string|null} language, field, snippet
	 */
	private static function locateMatch(array $rows, string $folded): array
	{
		foreach ($rows as $row) {
			if ($row['language_code'] === Language::DEFAULT_CODE && str_contains(self::fold((string)$row['name']), $folded)) {
				return [null, null, null];
			}
		}
		foreach ($rows as $row) {
			if (str_contains(self::fold((string)$row['name']), $folded)) {
				return [(string)$row['language_code'], 'name', (string)$row['name']];
			}
		}
		usort($rows, function (array $left, array $right): int {
			return ($right['language_code'] === Language::DEFAULT_CODE) <=> ($left['language_code'] === Language::DEFAULT_CODE);
		});
		foreach ($rows as $row) {
			$description = (string)($row['description'] ?? '');
			$snippet = self::snippet($description, $folded);
			if ($snippet !== null) {
				return [(string)$row['language_code'], 'description', $snippet];
			}
		}
		return [null, null, null];
	}

	/**
	 * The text around the first match, with an ellipsis on each cut side. Folding is per character so a
	 * position in the folded text maps back to the original one.
	 */
	private static function snippet(string $text, string $folded): ?string
	{
		if ($text === '' || $folded === '') {
			return null;
		}
		$characters = mb_str_split($text);
		$foldedText = '';
		$offsets = [];
		foreach ($characters as $index => $character) {
			$foldedCharacter = self::fold($character);
			$offsets[] = ['folded' => mb_strlen($foldedText), 'original' => $index];
			$foldedText .= $foldedCharacter;
		}
		$position = mb_strpos($foldedText, $folded);
		if ($position === false) {
			return null;
		}
		$start = 0;
		foreach ($offsets as $offset) {
			if ($offset['folded'] > $position) {
				break;
			}
			$start = $offset['original'];
		}
		$from = max(0, $start - self::SNIPPET_CONTEXT);
		$length = mb_strlen($folded) + 2 * self::SNIPPET_CONTEXT;
		$snippet = trim(implode('', array_slice($characters, $from, $length)));
		if ($from > 0) {
			$snippet = '…' . $snippet;
		}
		if ($from + $length < count($characters)) {
			$snippet .= '…';
		}
		return $snippet;
	}

	private static function escapeLike(string $value): string
	{
		return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
	}
}
