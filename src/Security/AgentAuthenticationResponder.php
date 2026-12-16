<?php

namespace App\Security;

use Override;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * The `agent` firewall's answer when a request is not authenticated: a one-line JSON error, never
 * Symfony's HTML error page - an agent reading 40 kB of markup either gets lost or burns its context.
 *
 * Serves both cases: no token at all (entry point) and a token that matched no enabled account
 * (failure handler). The second message never says which - unknown or disabled - so a caller cannot
 * probe which tokens once existed.
 */
class AgentAuthenticationResponder implements AuthenticationEntryPointInterface, AuthenticationFailureHandlerInterface
{
	#[Override]
	public function start(Request $request, ?AuthenticationException $authException = null): Response
	{
		return new JsonResponse(
			// No quotes or angle brackets: JsonResponse escapes them as \u0022 / \u003C, which reads as
			// noise wherever the raw body is shown (PowerShell prints it on every error).
			['error' => 'Missing bearer token: send the header Authorization: Bearer followed by your token.'],
			Response::HTTP_UNAUTHORIZED,
			['WWW-Authenticate' => 'Bearer realm="agent"']
		);
	}

	#[Override]
	public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
	{
		return new JsonResponse(
			['error' => 'Invalid or disabled token.'],
			Response::HTTP_UNAUTHORIZED,
			['WWW-Authenticate' => 'Bearer realm="agent", error="invalid_token"']
		);
	}
}
