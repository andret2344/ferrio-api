<?php

namespace App\Service\Algorithm;

use DateTimeImmutable;
use JetBrains\PhpStorm\ArrayShape;
use Override;
use Symfony\Component\Validator\Constraint;

readonly class NthDayOfWeekInMonthResolver implements AlgorithmResolverInterface
{
	#[Override]
	#[ArrayShape(['day' => "int", 'month' => "int"])]
	public function calculate(array $args, int $year): ?array
	{
		$nth = $args['nth'];
		$dayOfWeek = $args['dayOfWeek'];
		$month = $args['month'];

		$date = new DateTimeImmutable("$year-$month-01");
		$currentDow = (int)$date->format('N');

		$diff = ($dayOfWeek - $currentDow + 7) % 7;
		$firstOccurrence = $date->modify("+{$diff} days");
		$target = $firstOccurrence->modify('+' . ($nth - 1) . ' weeks');
		if ((int)$target->format('n') !== $month) {
			// The month has no fifth one this year.
			return null;
		}

		return [
			'day' => (int)$target->format('j'),
			'month' => $month
		];
	}

	#[Override]
	public function argsRules(): Constraint
	{
		return ArgRules::keys([
			'nth' => ArgRules::nth(),
			'dayOfWeek' => ArgRules::dayOfWeek(),
			'month' => ArgRules::month(),
		]);
	}
}
