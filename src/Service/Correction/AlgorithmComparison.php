<?php

namespace App\Service\Correction;

use App\DTO\AlgorithmDiff;
use App\Enum\Algorithm;
use App\Service\AlgorithmResolver;
use DateTimeImmutable;
use Throwable;

/**
 * Compares two values of the ALGORITHM field for the admin: the args in one key order, so a reordered
 * key is not shown as a change, and the dates both give, as a change may matter only years from now.
 */
readonly class AlgorithmComparison
{
	public const int YEARS_AHEAD = 15;

	private const string NO_DATE = 'no date';

	public function __construct(private AlgorithmResolver $resolver)
	{
	}

	/**
	 * @param array{algorithm: string, args: array<string, mixed>|null}|null $left
	 * @param array{algorithm: string, args: array<string, mixed>|null} $right
	 */
	public function compare(?array $left, array $right, int $year): AlgorithmDiff
	{
		$lastYear = $year + self::YEARS_AHEAD;
		$rightDates = $this->dates($right, $year, $lastYear);
		$leftName = null;
		$leftArgs = '';
		$dateChanges = null;
		if ($left !== null) {
			$leftName = self::name($left);
			$leftArgs = self::json($left['args']);
			$dateChanges = self::changes($this->dates($left, $year, $lastYear), $rightDates);
		}
		return new AlgorithmDiff(
			$leftName,
			self::name($right),
			$leftArgs,
			self::json($right['args']),
			array_slice($rightDates, 0, 2, true),
			$dateChanges,
			$lastYear,
		);
	}

	/**
	 * @param array<int, string> $left
	 * @param array<int, string> $right of the same years
	 * @return array<int, array{left: string, right: string}>
	 */
	private static function changes(array $left, array $right): array
	{
		$changes = [];
		foreach ($right as $year => $date) {
			if ($left[$year] !== $date) {
				$changes[$year] = ['left' => $left[$year], 'right' => $date];
			}
		}
		return $changes;
	}

	/**
	 * @param array{algorithm: string, args: array<string, mixed>|null} $value
	 * @return array<int, string> by year
	 */
	private function dates(array $value, int $from, int $to): array
	{
		$dates = [];
		foreach (range($from, $to) as $year) {
			$dates[$year] = $this->date($value, $year);
		}
		return $dates;
	}

	/**
	 * @param array{algorithm: string, args: array<string, mixed>|null} $value
	 */
	private function date(array $value, int $year): string
	{
		$algorithm = Algorithm::tryFrom($value['algorithm']);
		if ($algorithm === null || $value['args'] === null) {
			return self::NO_DATE;
		}
		try {
			$date = $this->resolver->resolve($algorithm, $value['args'], $year);
		} catch (Throwable) {
			// Args stored before their structure was checked may not fit the algorithm.
			return self::NO_DATE;
		}
		if ($date === null || !checkdate($date['month'], $date['day'], $year)) {
			return self::NO_DATE;
		}
		return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $date['month'], $date['day']))->format('j F');
	}

	/**
	 * @param array{algorithm: string, args: array<string, mixed>|null} $value
	 */
	private static function name(array $value): string
	{
		return Algorithm::tryFrom($value['algorithm'])?->label() ?? $value['algorithm'];
	}

	/**
	 * @param array<string, mixed>|null $args
	 */
	private static function json(?array $args): string
	{
		if ($args === null) {
			return '';
		}
		if ($args === []) {
			return '{}';
		}
		return json_encode(HolidayState::normalize($args), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
	}
}
