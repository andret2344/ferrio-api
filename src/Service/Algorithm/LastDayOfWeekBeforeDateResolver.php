<?php

namespace App\Service\Algorithm;

use DateTimeImmutable;
use JetBrains\PhpStorm\ArrayShape;
use Override;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Optional;
use Symfony\Component\Validator\Constraints\Sequentially;

readonly class LastDayOfWeekBeforeDateResolver implements AlgorithmResolverInterface
{
	#[Override]
	#[ArrayShape(['day' => "int", 'month' => "int"])]
	public function calculate(array $args, int $year): array
	{
		$dayOfWeek = $args['dayOfWeek'];
		$month = $args['month'];
		$day = $args['day'];
		$inclusive = $args['inclusive'] ?? true;

		$date = new DateTimeImmutable("$year-$month-$day");
		if (!$inclusive) {
			$date = $date->modify('-1 day');
		}

		$currentDow = (int)$date->format('N');
		$diff = ($currentDow - $dayOfWeek + 7) % 7;
		$target = $date->modify("-{$diff} days");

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
				'inclusive' => new Optional(ArgRules::boolean()),
			]),
			ArgRules::dayInMonth(),
		]);
	}
}
