<?php

namespace App\Tests\Enum;

use App\Enum\Algorithm;
use App\Service\AlgorithmResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The example args agents copy from GET /agent/vocabulary must give a date, or an agent following
 * them gets a 422 from POST /agent/corrections.
 */
class AlgorithmTest extends KernelTestCase
{
	/**
	 * @return iterable<string, array{Algorithm}>
	 */
	public static function algorithms(): iterable
	{
		foreach (Algorithm::cases() as $algorithm) {
			yield $algorithm->value => [$algorithm];
		}
	}

	#[DataProvider('algorithms')]
	public function testExampleArgsGiveADate(Algorithm $algorithm): void
	{
		$resolver = static::getContainer()->get(AlgorithmResolver::class);

		self::assertNotNull($resolver->resolve($algorithm, $algorithm->exampleArgs(), 2026));
	}
}
