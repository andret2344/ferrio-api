<?php

namespace App\Service\Correction;

use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A correction that cannot be filed, or a change that cannot be accepted; the message is shown as is
 * (to the agent, or to the admin) and the code is the HTTP status to answer with.
 */
class CorrectionException extends RuntimeException
{
	public static function invalid(string $message): self
	{
		return new self($message, Response::HTTP_UNPROCESSABLE_ENTITY);
	}

	public static function notFound(string $message): self
	{
		return new self($message, Response::HTTP_NOT_FOUND);
	}

	public static function conflict(string $message): self
	{
		return new self($message, Response::HTTP_CONFLICT);
	}
}
