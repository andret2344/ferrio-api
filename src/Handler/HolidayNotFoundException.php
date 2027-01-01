<?php

namespace App\Handler;

use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * A report names a holiday that is not in the database, usually one deleted after the client cached it.
 * Uncaught it is the 400 that /v{2,3}/report has always answered; /v3/users/reports turns it into a 404.
 */
final class HolidayNotFoundException extends BadRequestHttpException
{
	public function __construct()
	{
		parent::__construct('Metadata not found');
	}
}
