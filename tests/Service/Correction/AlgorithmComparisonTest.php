<?php

namespace App\Tests\Service\Correction;

use App\Enum\Algorithm;
use App\Service\Correction\AlgorithmComparison;
use Override;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class AlgorithmComparisonTest extends KernelTestCase
{
	private AlgorithmComparison $comparison;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();
		$this->comparison = static::getContainer()->get(AlgorithmComparison::class);
	}

	public function testAChangeThatMattersOnlyYearsLaterIsFound(): void
	{
		$diff = $this->comparison->compare(
			self::beforeDate(['day' => 27, 'dayOfWeek' => 3, 'inclusive' => false, 'month' => 4]),
			self::beforeDate(['day' => 27, 'month' => 4, 'dayOfWeek' => 3, 'inclusive' => true]),
			2026,
		);

		self::assertSame([2026 => '22 April', 2027 => '21 April'], $diff->gives);
		self::assertSame([2033 => ['left' => '20 April', 'right' => '27 April']], array_slice($diff->dateChanges ?? [], 0, 1, true));
		self::assertSame(2041, $diff->lastYear);
	}

	public function testReorderedKeysReadTheSame(): void
	{
		$diff = $this->comparison->compare(
			self::beforeDate(['day' => 20, 'dayOfWeek' => 5, 'month' => 3]),
			self::beforeDate(['month' => 3, 'day' => 20, 'dayOfWeek' => 5]),
			2026,
		);

		self::assertSame($diff->leftArgs, $diff->rightArgs);
		self::assertSame("{\n    \"day\": 20,\n    \"dayOfWeek\": 5,\n    \"month\": 3\n}", $diff->rightArgs);
		self::assertSame([], $diff->dateChanges);
	}

	public function testAYearLeftOutOfTheListHasNoDate(): void
	{
		$diff = $this->comparison->compare(
			['algorithm' => Algorithm::HARDCODED_DATES->value, 'args' => ['2026' => '12.9']],
			['algorithm' => Algorithm::HARDCODED_DATES->value, 'args' => ['2027' => '11.9', '2026' => '12.9']],
			2026,
		);

		self::assertSame([2027 => ['left' => 'no date', 'right' => '11 September']], $diff->dateChanges);
	}

	public function testWithoutAStoredValueThereIsNothingToCompare(): void
	{
		$diff = $this->comparison->compare(null, ['algorithm' => Algorithm::EARTH_HOUR->value, 'args' => []], 2026);

		self::assertNull($diff->leftName);
		self::assertNull($diff->dateChanges);
		self::assertSame('{}', $diff->rightArgs);
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array{algorithm: string, args: array<string, mixed>}
	 */
	private static function beforeDate(array $args): array
	{
		return ['algorithm' => Algorithm::LAST_DAY_OF_WEEK_BEFORE_DATE->value, 'args' => $args];
	}
}
