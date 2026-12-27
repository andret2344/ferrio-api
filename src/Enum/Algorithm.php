<?php

namespace App\Enum;

use App\Service\Algorithm\FixedDateWithChangesResolver;
use App\Service\Algorithm\FirstDayOfWeekAfterDateResolver;
use App\Service\Algorithm\EarthHourResolver;
use App\Service\Algorithm\EasterOffsetResolver;
use App\Service\Algorithm\HardcodedDatesResolver;
use App\Service\Algorithm\LastDayOfWeekBeforeDateResolver;
use App\Service\Algorithm\LastNthDayOfWeekInMonthResolver;
use App\Service\Algorithm\LeapYearDateResolver;
use App\Service\Algorithm\NearestDayOfWeekToDateResolver;
use App\Service\Algorithm\NthDayOfWeekInMonthResolver;
use App\Service\Algorithm\NthDayThenNextDayOfWeekResolver;

enum Algorithm: string
{
	case NTH_DAY_OF_WEEK_IN_MONTH = 'nth_day_of_week_in_month';
	case LAST_NTH_DAY_OF_WEEK_IN_MONTH = 'last_nth_day_of_week_in_month';
	case FIRST_DAY_OF_WEEK_AFTER_DATE = 'first_day_of_week_after_date';
	case LAST_DAY_OF_WEEK_BEFORE_DATE = 'last_day_of_week_before_date';
	case NEAREST_DAY_OF_WEEK_TO_DATE = 'nearest_day_of_week_to_date';
	case NTH_DAY_THEN_NEXT_DAY_OF_WEEK = 'nth_day_then_next_day_of_week';
	case LEAP_YEAR_DATE = 'leap_year_date';
	case EARTH_HOUR = 'earth_hour';
	case EASTER_OFFSET = 'easter_offset';
	case HARDCODED_DATES = 'hardcoded_dates';
	case FIXED_DATE_WITH_CHANGES = 'fixed_date_with_changes';

	/**
	 * Human-readable name — the only thing an admin ever sees; the snake_case value stays the wire
	 * format (DB column, JSON payloads, the algorithm `<select>`'s option values).
	 */
	public function label(): string
	{
		return match ($this) {
			self::NTH_DAY_OF_WEEK_IN_MONTH => 'N-th day of week in month',
			self::LAST_NTH_DAY_OF_WEEK_IN_MONTH => 'N-th last day of week in month',
			self::FIRST_DAY_OF_WEEK_AFTER_DATE => 'First day of week after date',
			self::LAST_DAY_OF_WEEK_BEFORE_DATE => 'Last day of week before date',
			self::NEAREST_DAY_OF_WEEK_TO_DATE => 'Nearest day of week to date',
			self::NTH_DAY_THEN_NEXT_DAY_OF_WEEK => 'N-th day of week, then next day of week',
			self::LEAP_YEAR_DATE => 'Leap year date',
			self::EARTH_HOUR => 'Earth Hour',
			self::EASTER_OFFSET => 'Easter offset',
			self::HARDCODED_DATES => 'Hardcoded dates',
			self::FIXED_DATE_WITH_CHANGES => 'Fixed date with changes',
		};
	}

	/**
	 * Args that give a date, served to agents in GET /agent/vocabulary as the shape to follow. dayOfWeek
	 * is ISO 1-7 (Monday-Sunday); hardcoded dates map a year to "day.month". AlgorithmTest resolves
	 * every example, so a new case needs one that works.
	 *
	 * @return array<string, mixed>
	 */
	public function exampleArgs(): array
	{
		return match ($this) {
			self::NTH_DAY_OF_WEEK_IN_MONTH => ['nth' => 4, 'dayOfWeek' => 4, 'month' => 11],
			self::LAST_NTH_DAY_OF_WEEK_IN_MONTH => ['nth' => 1, 'dayOfWeek' => 1, 'month' => 5],
			self::FIRST_DAY_OF_WEEK_AFTER_DATE => ['dayOfWeek' => 6, 'month' => 5, 'day' => 19],
			self::LAST_DAY_OF_WEEK_BEFORE_DATE => ['dayOfWeek' => 5, 'month' => 3, 'day' => 20],
			self::NEAREST_DAY_OF_WEEK_TO_DATE => ['dayOfWeek' => 6, 'month' => 6, 'day' => 17],
			self::NTH_DAY_THEN_NEXT_DAY_OF_WEEK => ['nth' => 1, 'dayOfWeek' => 1, 'month' => 7, 'afterDayOfWeek' => 2],
			self::LEAP_YEAR_DATE => ['leapDay' => 29, 'leapMonth' => 2, 'nonLeapDay' => 1, 'nonLeapMonth' => 3],
			self::EARTH_HOUR => [],
			self::EASTER_OFFSET => ['offset' => 60],
			self::HARDCODED_DATES => ['2026' => '12.9', '2027' => '11.9'],
			self::FIXED_DATE_WITH_CHANGES => ['defaultDay' => 6, 'defaultMonth' => 4, 'changes' => [['fromYear' => 2023, 'day' => 23, 'month' => 4]]],
		};
	}

	/**
	 * Whether the algorithm needs args at all; one that does not is stored with `{}`.
	 */
	public function takesArgs(): bool
	{
		return $this !== self::EARTH_HOUR;
	}

	/**
	 * @return class-string<\App\Service\Algorithm\AlgorithmResolverInterface>
	 */
	public function resolverClass(): string
	{
		return match ($this) {
			self::NTH_DAY_OF_WEEK_IN_MONTH => NthDayOfWeekInMonthResolver::class,
			self::LAST_NTH_DAY_OF_WEEK_IN_MONTH => LastNthDayOfWeekInMonthResolver::class,
			self::FIRST_DAY_OF_WEEK_AFTER_DATE => FirstDayOfWeekAfterDateResolver::class,
			self::LAST_DAY_OF_WEEK_BEFORE_DATE => LastDayOfWeekBeforeDateResolver::class,
			self::NEAREST_DAY_OF_WEEK_TO_DATE => NearestDayOfWeekToDateResolver::class,
			self::NTH_DAY_THEN_NEXT_DAY_OF_WEEK => NthDayThenNextDayOfWeekResolver::class,
			self::LEAP_YEAR_DATE => LeapYearDateResolver::class,
			self::EARTH_HOUR => EarthHourResolver::class,
			self::EASTER_OFFSET => EasterOffsetResolver::class,
			self::HARDCODED_DATES => HardcodedDatesResolver::class,
			self::FIXED_DATE_WITH_CHANGES => FixedDateWithChangesResolver::class,
		};
	}
}
