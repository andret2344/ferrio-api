<?php

namespace App\Service\Import;

use App\Entity\HolidayImportDescription;
use RuntimeException;

/**
 * A merged description sent on top of a version that is no longer the current one: someone merged in
 * between. Carries the current version, so the agent can merge again from it.
 */
class DescriptionConflictException extends RuntimeException
{
	public function __construct(public readonly ?HolidayImportDescription $current)
	{
		parent::__construct('The description changed since the version you merged.');
	}
}
