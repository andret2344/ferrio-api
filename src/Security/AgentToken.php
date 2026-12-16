<?php

namespace App\Security;

/**
 * Agent API tokens: 256 random bits behind a recognizable prefix, so a token that leaks into a
 * repository or a log is caught by secret scanners and is obviously ours.
 *
 * Only the SHA-256 is stored. A slow password hash buys nothing for a value with this much entropy,
 * and a plain digest is what lets the handler find the account with one indexed lookup.
 */
final class AgentToken
{
	public const string PREFIX = 'ferrio_agt_';

	public static function generate(): string
	{
		return self::PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
	}

	public static function hash(string $token): string
	{
		return hash('sha256', $token);
	}
}
