<?php

namespace App\Service;

/**
 * Gives a request that waits for Anthropic the time to do so. PHP stops a web request after 30 seconds
 * by default, waiting included, while a searched answer often takes longer: the admin got a bare 500
 * for an answer that was still on its way.
 */
final class AnthropicTimeLimit
{
	/** For the work around the call, and so that the HTTP client's own timeout, which can be handled, comes first. */
	private const int MARGIN_SECONDS = 30;

	/**
	 * Call before every request to Anthropic: the limit counts from here anew. No limit (the command
	 * line, the tests) stays no limit.
	 */
	public static function allow(int $timeoutSeconds): void
	{
		if ((int)ini_get('max_execution_time') === 0) {
			return;
		}
		set_time_limit($timeoutSeconds + self::MARGIN_SECONDS);
	}
}
