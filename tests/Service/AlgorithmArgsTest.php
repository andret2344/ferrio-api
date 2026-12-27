<?php

namespace App\Tests\Service;

use App\Enum\Algorithm;
use App\Service\AlgorithmResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Which args may be stored with an algorithm (AlgorithmResolver::givesDate). PHP warnings are silenced as
 * in production, where a missing key does not throw.
 */
class AlgorithmArgsTest extends KernelTestCase
{
	/**
	 * @return iterable<string, array{Algorithm, array<string, mixed>, bool}>
	 */
	public static function args(): iterable
	{
		$year = (int)date('Y');
		yield 'Earth Hour takes none' => [Algorithm::EARTH_HOUR, [], true];
		yield 'complete' => [Algorithm::EASTER_OFFSET, ['offset' => 60], true];
		yield 'next year only' => [Algorithm::HARDCODED_DATES, [$year + 1 => '1.2'], true];
		yield 'missing key' => [Algorithm::EASTER_OFFSET, [], false];
		yield 'typo in a key' => [Algorithm::LAST_NTH_DAY_OF_WEEK_IN_MONTH, ['nth' => 1, 'dayOfWeek' => 1, 'mnth' => 5], false];
		yield 'last year only' => [Algorithm::HARDCODED_DATES, [$year - 1 => '1.2'], false];
		yield 'no such day' => [Algorithm::HARDCODED_DATES, [$year => '31.2'], false];
		yield 'date without a month' => [Algorithm::HARDCODED_DATES, [$year => '31'], false];
	}

	/**
	 * @param array<string, mixed> $args
	 */
	#[DataProvider('args')]
	public function testGivesDate(Algorithm $algorithm, array $args, bool $expected): void
	{
		$resolver = self::getContainer()->get(AlgorithmResolver::class);
		set_error_handler(static fn(): bool => true);
		try {
			$actual = $resolver->givesDate($algorithm, $args);
		} finally {
			restore_error_handler();
		}

		self::assertSame($expected, $actual);
	}
}
