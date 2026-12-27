<?php

namespace App\Service;

use App\Enum\Algorithm;
use App\Service\Algorithm\AlgorithmResolverInterface;
use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Validator\Validator\ValidatorInterface;

readonly class AlgorithmResolver
{
	public function __construct(
		#[AutowireLocator(AlgorithmResolverInterface::class)]
		private ServiceLocator     $resolvers,
		private ValidatorInterface $validator,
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
	 * Why args may not be stored with the algorithm; empty when they may. First their structure, by the
	 * resolver's own rules, then whether they give a date this year or next, as dates listed by year run out.
	 *
	 * @param array<string, mixed> $args
	 *
	 * @return list<string>
	 */
	public function argsErrors(Algorithm $algorithm, array $args): array
	{
		$errors = [];
		foreach ($this->validator->validate($args, $this->resolvers->get($algorithm->resolverClass())->argsRules()) as $violation) {
			$key = str_replace(['][', '[', ']'], ['.', '', ''], $violation->getPropertyPath());
			$errors[] = sprintf('"%s" %s', $key, $violation->getMessage());
		}
		if ($errors !== []) {
			return $errors;
		}
		$year = (int)(new DateTimeImmutable())->format('Y');
		if (!$this->isDateIn($algorithm, $args, $year) && !$this->isDateIn($algorithm, $args, $year + 1)) {
			return ['no date this year or next'];
		}
		return [];
	}

	/**
	 * @param array<string, mixed> $args of a correct structure
	 */
	private function isDateIn(Algorithm $algorithm, array $args, int $year): bool
	{
		$date = $this->resolve($algorithm, $args, $year);
		return $date !== null && checkdate($date['month'], $date['day'], $year);
	}
}
