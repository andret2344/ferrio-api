<?php

namespace App\Enum;

/**
 * The admin's decision on one change; a change with none is waiting (or replaced, see CorrectionItemStatus).
 */
enum CorrectionDecision: string
{
	case ACCEPTED = 'accepted';
	case REJECTED = 'rejected';
}
