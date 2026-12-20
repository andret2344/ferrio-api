<?php

namespace App\Enum;

/**
 * Where a whole correction stands, derived from its changes (CorrectionItemStatus), never stored.
 */
enum CorrectionStatus: string
{
	/** At least one change is still pending. */
	case WAITING = 'waiting';

	/** Nothing pending, every change accepted. */
	case ACCEPTED = 'accepted';

	/** Nothing pending, some accepted and some not. */
	case PARTLY_ACCEPTED = 'partly_accepted';

	/** Nothing pending or accepted, and at least one change rejected by the admin. */
	case REJECTED = 'rejected';

	/** Nothing accepted or rejected: replaced by a newer correction, or the holiday was deleted. */
	case REPLACED = 'replaced';

	/** A request that filed nothing (noop, or everything rejected before). */
	case NOT_FILED = 'not_filed';

	public function label(): string
	{
		return match ($this) {
			self::WAITING => 'Waiting',
			self::ACCEPTED => 'Accepted',
			self::PARTLY_ACCEPTED => 'Partly accepted',
			self::REJECTED => 'Rejected',
			self::REPLACED => 'Replaced',
			self::NOT_FILED => 'Not filed',
		};
	}

	/**
	 * @param list<CorrectionItemStatus> $items
	 */
	public static function of(CorrectionVerdict $verdict, array $items): self
	{
		if (!$verdict->filed() || $items === []) {
			return self::NOT_FILED;
		}
		$count = fn(CorrectionItemStatus $status) => count(array_filter($items, fn(CorrectionItemStatus $item) => $item === $status));
		if ($count(CorrectionItemStatus::PENDING) > 0) {
			return self::WAITING;
		}
		$accepted = $count(CorrectionItemStatus::ACCEPTED);
		if ($accepted === count($items)) {
			return self::ACCEPTED;
		}
		if ($accepted > 0) {
			return self::PARTLY_ACCEPTED;
		}
		if ($count(CorrectionItemStatus::REJECTED) > 0) {
			return self::REJECTED;
		}
		return self::REPLACED;
	}
}
