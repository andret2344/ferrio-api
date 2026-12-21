<?php

namespace App\Http;

use RuntimeException;

/**
 * A request body that cannot be accepted, with every reason the caller should see.
 */
final class InvalidPayload extends RuntimeException
{
	/**
	 * @param list<string> $errors
	 */
	public function __construct(public readonly array $errors)
	{
		parent::__construct(implode(' ', $errors));
	}

	public static function because(string $error): self
	{
		return new self([$error]);
	}
}
