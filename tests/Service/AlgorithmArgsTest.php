<?php

namespace App\Tests\Service;

use App\Enum\Algorithm;
use App\Service\AlgorithmResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Which args may be stored with an algorithm (AlgorithmResolver::argsErrors).
 */
class AlgorithmArgsTest extends KernelTestCase
{
	/**
	 * @return iterable<string, array{Algorithm, array<string, mixed>, list<string>}>
	 */
	public static function args(): iterable
	{
		foreach (Algorithm::cases() as $algorithm) {
			// The listed years of its example run out; "next year only" stands in for it.
			if ($algorithm !== Algorithm::HARDCODED_DATES) {
				yield 'example of ' . $algorithm->value => [$algorithm, $algorithm->exampleArgs(), []];
			}
		}
		$year = (int)date('Y');
		$after = ['dayOfWeek' => 6, 'month' => 5, 'day' => 19];
		$leap = ['leapDay' => 29, 'leapMonth' => 2, 'nonLeapDay' => 1, 'nonLeapMonth' => 3];
		$changing = ['defaultDay' => 6, 'defaultMonth' => 4];

		yield 'next year only' => [Algorithm::HARDCODED_DATES, [$year + 1 => '1.2'], []];
		yield 'optional key' => [Algorithm::FIRST_DAY_OF_WEEK_AFTER_DATE, [...$after, 'inclusive' => false], []];
		yield 'args where none are taken' => [Algorithm::EARTH_HOUR, ['x' => 1], ['"x" is not a known key']];
		yield 'missing key' => [Algorithm::EASTER_OFFSET, [], ['"offset" is missing']];
		yield 'typo in an optional key' => [Algorithm::FIRST_DAY_OF_WEEK_AFTER_DATE, [...$after, 'inclusve' => false], ['"inclusve" is not a known key']];
		yield 'optional key of a wrong type' => [Algorithm::LAST_DAY_OF_WEEK_BEFORE_DATE, [...$after, 'inclusive' => 'no'], ['"inclusive" must be true or false']];
		yield 'number as text' => [Algorithm::EASTER_OFFSET, ['offset' => '60'], ['"offset" must be a whole number from -366 to 366']];
		yield 'null' => [Algorithm::EASTER_OFFSET, ['offset' => null], ['"offset" must be a whole number from -366 to 366']];
		yield 'every error at once' => [Algorithm::NTH_DAY_OF_WEEK_IN_MONTH, ['nth' => 1, 'dayOfWeek' => 9, 'month' => 13], ['"dayOfWeek" must be a whole number from 1 to 7', '"month" must be a whole number from 1 to 12']];
		yield 'day the month does not have' => [Algorithm::NEAREST_DAY_OF_WEEK_TO_DATE, ['dayOfWeek' => 1, 'month' => 6, 'day' => 31], ['"day" does not exist in that month']];
		yield 'leap day the month does not have' => [Algorithm::LEAP_YEAR_DATE, [...$leap, 'leapDay' => 30], ['"leapDay" does not exist in that month']];
		yield 'February 29 outside leap years' => [Algorithm::LEAP_YEAR_DATE, [...$leap, 'nonLeapDay' => 29, 'nonLeapMonth' => 2], ['"nonLeapDay" does not exist in that month']];
		yield 'far change' => [Algorithm::FIXED_DATE_WITH_CHANGES, [...$changing, 'changes' => [['fromYear' => 2090, 'day' => 40, 'month' => 4]]], ['"changes.0.day" must be a whole number from 1 to 31']];
		yield 'changes not a list' => [Algorithm::FIXED_DATE_WITH_CHANGES, [...$changing, 'changes' => ['fromYear' => 2023]], ['"changes" must be a list']];
		yield 'change not an object' => [Algorithm::FIXED_DATE_WITH_CHANGES, [...$changing, 'changes' => [5]], ['"changes.0" must be an object']];
		yield 'not a year' => [Algorithm::HARDCODED_DATES, ['x' => '1.2'], ['"x" is not a four-digit year']];
		yield 'date without a month' => [Algorithm::HARDCODED_DATES, [$year => '31'], [sprintf('"%d" must be a "day.month" text, like "12.9"', $year)]];
		yield 'no such date' => [Algorithm::HARDCODED_DATES, [$year => '31.2'], [sprintf('"%d" is not a date of that year', $year)]];
		yield 'no dates' => [Algorithm::HARDCODED_DATES, [], ['no date this year or next']];
		yield 'last year only' => [Algorithm::HARDCODED_DATES, [$year - 1 => '1.2'], ['no date this year or next']];
	}

	/**
	 * @param array<string, mixed> $args
	 * @param list<string> $errors
	 */
	#[DataProvider('args')]
	public function testArgsErrors(Algorithm $algorithm, array $args, array $errors): void
	{
		self::assertSame($errors, self::getContainer()->get(AlgorithmResolver::class)->argsErrors($algorithm, $args));
	}
}
