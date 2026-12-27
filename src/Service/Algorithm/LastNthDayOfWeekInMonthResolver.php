<?php

namespace App\Service\Algorithm;

use DateTimeImmutable;
use JetBrains\PhpStorm\ArrayShape;
use Override;
use Symfony\Component\Validator\Constraint;

readonly class LastNthDayOfWeekInMonthResolver implements AlgorithmResolverInterface
{
	#[Override]
	#[ArrayShape(['day' => "int", 'month' => "int"])]
	public function calculate(array $args, int $year): ?array
	{
		$nth = $args['nth'];
		$dayOfWeek = $args['dayOfWeek'];
		$month = $args['month'];

		$date = new DateTimeImmutable("$year-$month-01");
		$lastDay = (int)$date->format('t');
		$lastDate = new DateTimeImmutable("$year-$month-$lastDay");
		$currentDow = (int)$lastDate->format('N');

		$diff = ($currentDow - $dayOfWeek + 7) % 7;
		$lastOccurrence = $lastDate->modify("-{$diff} days");
		$target = $lastOccurrence->modify('-' . ($nth - 1) . ' weeks');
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
