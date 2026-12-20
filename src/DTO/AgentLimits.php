<?php

namespace App\DTO;

/**
 * An agent account's own limits; a null one means the default in AgentQuota.
 */
final readonly class AgentLimits
{
	public function __construct(
		public ?int $submissions = null,
		public ?int $pending = null,
		public ?int $corrections = null,
		public ?int $correctionsPending = null,
	)
	{
	}

	/**
	 * @return array<string, int|null> snake_case, as stored in the account history
	 */
	public function toArray(): array
	{
		return [
			'submissions' => $this->submissions,
			'pending' => $this->pending,
			'corrections' => $this->corrections,
			'corrections_pending' => $this->correctionsPending,
		];
	}

	public function equals(self $other): bool
	{
		return $this->toArray() === $other->toArray();
	}
}
