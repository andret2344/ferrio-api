<?php

namespace App\Service\Import;

use App\DTO\HolidayCandidate;
use App\DTO\ImportTile;
use App\Entity\HolidayImportCandidate;
use App\Enum\ImportCandidateStatus;

/**
 * Where a tile stands against the stored holidays, for one snapshot of them. Built once per request
 * (`HolidayImportService::evaluator()`), because every caller evaluates many tiles against the same
 * candidates.
 *
 * Names are compared by `HolidayNameMatcher` only; the country decides which of the same-name holidays
 * may be this one. A stored holiday of another country than the tile's is a different holiday by
 * default - one name ("Święto Niepodległości") is stored for many countries - and is only reported
 * as `elsewhere`. A country missing on either side (an agent that gave none, an international holiday) rules nothing
 * out. An explicit link ("This is it", an agent's `same`) wins over both.
 */
final readonly class TileEvaluator
{
	/** @var array<string, HolidayCandidate> */
	private array $index;

	/**
	 * @param HolidayCandidate[] $candidates
	 */
	public function __construct(private array $candidates)
	{
		$index = [];
		foreach ($candidates as $candidate) {
			$index[self::key($candidate->kind, $candidate->metadataId)] = $candidate;
		}
		$this->index = $index;
	}

	public static function key(string $kind, int $metadataId): string
	{
		return $kind . ':' . $metadataId;
	}

	public function has(string $key): bool
	{
		return isset($this->index[$key]);
	}

	/**
	 * @param list<string> $keys
	 * @return array<string, HolidayCandidate>
	 */
	public function only(array $keys): array
	{
		return array_intersect_key($this->index, array_flip($keys));
	}

	/**
	 * @param string[] $tokens
	 * @return list<HolidayCandidate> the stored holidays the matcher takes for this name
	 */
	public function sameName(array $tokens): array
	{
		return array_filter(
			$this->candidates,
			fn(HolidayCandidate $candidate) => HolidayNameMatcher::scoreTokens($tokens, $candidate->tokens) >= HolidayNameMatcher::MATCH_THRESHOLD
		) |> array_values(...);
	}

	/**
	 * @param list<string> $countries the countries the tile's submissions gave
	 */
	public function evaluate(HolidayImportCandidate $tile, array $countries): ImportTile
	{
		$match = null;
		if ($tile->isLinked()) {
			// A link to a holiday deleted since falls back to matching by name.
			$match = $this->index[self::key((string)$tile->linkedKind, (int)$tile->linkedMetadataId)] ?? null;
		}
		if ($match === null) {
			return $this->byName($tile, $countries);
		}
		return $this->against($tile, $match, []);
	}

	/**
	 * A tile with no link: the best stored name decides - none, a close one to confirm, or the holiday.
	 *
	 * @param list<string> $countries
	 */
	private function byName(HolidayImportCandidate $tile, array $countries): ImportTile
	{
		['ranked' => $ranked, 'elsewhere' => $elsewhere] = $this->rank($tile, $countries);
		$best = $ranked[0] ?? null;
		if ($best === null || $best['score'] < HolidayNameMatcher::CANDIDATE_THRESHOLD) {
			return new ImportTile($tile, ImportCandidateStatus::MISSING, elsewhere: $elsewhere);
		}
		if ($best['score'] < HolidayNameMatcher::MATCH_THRESHOLD) {
			$alternatives = array_filter(
				array_slice($ranked, 0, HolidayImportService::MAX_ALTERNATIVES),
				fn(array $entry) => $entry['score'] >= HolidayNameMatcher::CANDIDATE_THRESHOLD
			) |> array_values(...);
			return new ImportTile($tile, ImportCandidateStatus::AMBIGUOUS, null, $alternatives, elsewhere: $elsewhere);
		}
		return $this->against($tile, $best['candidate'], $elsewhere);
	}

	/**
	 * The tile is this stored holiday: settled, unless a source gave it a date not stored and not ignored.
	 *
	 * @param list<HolidayCandidate> $elsewhere
	 */
	private function against(HolidayImportCandidate $tile, HolidayCandidate $match, array $elsewhere): ImportTile
	{
		if ($match->kind === 'floating') {
			// A floating holiday has no single date a source could contradict.
			return new ImportTile($tile, ImportCandidateStatus::RESOLVED, $match);
		}
		$conflicts = array_filter(
			$tile->sortedDates(),
			fn(array $date) => ($date['day'] !== $match->day || $date['month'] !== $match->month)
				&& !$tile->isPairIgnored(HolidayImportCandidate::datePair((int)$match->day, (int)$match->month, $date['day'], $date['month']))
		) |> array_values(...);
		if ($conflicts === []) {
			return new ImportTile($tile, ImportCandidateStatus::RESOLVED, $match);
		}
		return new ImportTile($tile, ImportCandidateStatus::DATE_MISMATCH, $match, [], $conflicts, elsewhere: $elsewhere);
	}

	/**
	 * @param list<string> $countries
	 * @return array{
	 *     ranked: list<array{candidate: HolidayCandidate, score: float}>,
	 *     elsewhere: list<HolidayCandidate>
	 * } candidates best first - on equal scores a stored holiday on the tile's main date wins, so the
	 *   order never depends on load order - and the same-name holidays of other countries left out
	 */
	private function rank(HolidayImportCandidate $tile, array $countries): array
	{
		$tokens = HolidayNameMatcher::tokens($tile->name);
		$primary = $tile->primaryDate();
		$ranked = [];
		$elsewhere = [];
		foreach ($this->candidates as $candidate) {
			if ($tile->isDistinctFrom($candidate->key())) {
				continue;
			}
			$score = HolidayNameMatcher::scoreTokens($tokens, $candidate->tokens);
			if ($score <= 0.0) {
				continue;
			}
			if ($countries !== [] && $candidate->countryCode !== null && !in_array($candidate->countryCode, $countries, true)) {
				if ($score >= HolidayNameMatcher::MATCH_THRESHOLD) {
					$elsewhere[] = $candidate;
				}
				continue;
			}
			$sameDate = $primary !== null && $candidate->day === $primary['day'] && $candidate->month === $primary['month'];
			$ranked[] = ['candidate' => $candidate, 'score' => $score, 'same_date' => $sameDate];
		}
		usort($ranked, function (array $left, array $right): int {
			if ($left['score'] !== $right['score']) {
				return $right['score'] <=> $left['score'];
			}
			return $right['same_date'] <=> $left['same_date'];
		});
		usort($elsewhere, fn(HolidayCandidate $left, HolidayCandidate $right) => [$left->month, $left->day] <=> [$right->month, $right->day]);
		return [
			'ranked' => array_map(fn(array $entry) => ['candidate' => $entry['candidate'], 'score' => $entry['score']], $ranked),
			'elsewhere' => $elsewhere,
		];
	}
}
