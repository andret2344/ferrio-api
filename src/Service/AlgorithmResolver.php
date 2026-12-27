<?php

namespace App\Service;

use App\Enum\Algorithm;
use App\Service\Algorithm\AlgorithmResolverInterface;
use DateTimeImmutable;
use ErrorException;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Throwable;

readonly class AlgorithmResolver
{
	public function __construct(
		#[AutowireLocator(AlgorithmResolverInterface::class)]
		private ServiceLocator $resolvers,
	)
	{
	}

	/**
	 * @param array<string, mixed> $args
	 *
	 * @return array{day: int, month: int}|null
	 */
	public function resolve(Algorithm $algorithm, array $args, int $year): ?array
	{
		return $this->resolvers->get($algorithm->resolverClass())->calculate($args, $year);
	}

	/**
	 * Whether args may be stored with the algorithm: they give a real date this year or next.
	 *
	 * @param array<string, mixed> $args
	 */
	public function givesDate(Algorithm $algorithm, array $args): bool
	{
		$year = (int)(new DateTimeImmutable())->format('Y');
		return $this->isDateIn($algorithm, $args, $year) || $this->isDateIn($algorithm, $args, $year + 1);
	}

	/**
	 * A missing key is only a PHP warning in production and the resolver would go on with null, so
	 * warnings count as failures here.
	 *
	 * @param array<string, mixed> $args
	 */
	private function isDateIn(Algorithm $algorithm, array $args, int $year): bool
	{
		set_error_handler(static function (int $level, string $message, string $file, int $line): never {
			throw new ErrorException($message, 0, $level, $file, $line);
		});
		try {
			$date = $this->resolve($algorithm, $args, $year);
			return $date !== null && checkdate($date['month'], $date['day'], $year);
		} catch (Throwable) {
			return false;
		} finally {
			restore_error_handler();
		}
	}
}
