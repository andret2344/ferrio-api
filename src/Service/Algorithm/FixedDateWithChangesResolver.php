<?php

namespace App\Service\Algorithm;

use JetBrains\PhpStorm\ArrayShape;
use Override;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\All;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Component\Validator\Constraints\Type;

readonly class FixedDateWithChangesResolver implements AlgorithmResolverInterface
{
	#[Override]
	#[ArrayShape(['day' => "int", 'month' => "int"])]
	public function calculate(array $args, int $year): array
	{
		$day = $args['defaultDay'];
		$month = $args['defaultMonth'];

		foreach ($args['changes'] as $change) {
			if ($year >= $change['fromYear']) {
				$day = $change['day'];
				$month = $change['month'];
			}
		}

		return [
			'day' => $day,
			'month' => $month,
		];
	}

	#[Override]
	public function argsRules(): Constraint
	{
		$change = new Sequentially([
			ArgRules::keys([
				'fromYear' => ArgRules::integer(1, 9999),
				'day' => ArgRules::day(),
				'month' => ArgRules::month(),
			]),
			ArgRules::dayInMonth(),
		]);
		return new Sequentially([
			ArgRules::keys([
				'defaultDay' => ArgRules::day(),
				'defaultMonth' => ArgRules::month(),
				'changes' => new Sequentially([
					new NotNull(message: 'must be a list'),
					new Type(type: 'list', message: 'must be a list'),
					new All([$change]),
				]),
			]),
			ArgRules::dayInMonth('defaultDay', 'defaultMonth'),
		]);
	}
}
