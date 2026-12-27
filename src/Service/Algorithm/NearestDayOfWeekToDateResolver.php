<?php

namespace App\Service\Algorithm;

use DateTimeImmutable;
use JetBrains\PhpStorm\ArrayShape;
use Override;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Sequentially;

readonly class NearestDayOfWeekToDateResolver implements AlgorithmResolverInterface
{
	#[ArrayShape(['day' => "int", 'month' => "int"])]
	#[Override]
	public function calculate(array $args, int $year): array
	{
		$dayOfWeek = $args['dayOfWeek'];
		$month = $args['month'];
		$day = $args['day'];

		$date = new DateTimeImmutable("$year-$month-$day");
		$currentDow = (int)$date->format('N');

		$forward = ($dayOfWeek - $currentDow + 7) % 7;
		$backward = ($currentDow - $dayOfWeek + 7) % 7;

		$target = $forward <= $backward
			? $date->modify("+{$forward} days")
			: $date->modify("-{$backward} days");

		return [
			'day' => (int)$target->format('j'),
			'month' => (int)$target->format('n')
		];
	}

	#[Override]
	public function argsRules(): Constraint
	{
		return new Sequentially([
			ArgRules::keys([
				'dayOfWeek' => ArgRules::dayOfWeek(),
				'month' => ArgRules::month(),
				'day' => ArgRules::day(),
			]),
			ArgRules::dayInMonth(),
		]);
	}
}
