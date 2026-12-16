<?php

namespace App\Security;

use App\Repository\AgentAccountRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/**
 * Resolves the bearer token of the `agent` firewall. The token is read from the Authorization header
 * only (Symfony's default extractor): a token in the query string would end up in the access logs, so
 * it is not looked at and the request is refused like an anonymous one.
 */
class AgentTokenHandler implements AccessTokenHandlerInterface
{
	public function __construct(
		private readonly AgentAccountRepository $accounts,
		private readonly EntityManagerInterface $entityManager,
	)
	{
	}

	#[Override]
	public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
	{
		if (!str_starts_with($accessToken, AgentToken::PREFIX)) {
			throw new BadCredentialsException('Invalid token.');
		}
		$account = $this->accounts->findOneByTokenHash(AgentToken::hash($accessToken));
		if ($account === null || $account->disabled) {
			throw new BadCredentialsException('Invalid token.');
		}

		$account->markUsed(new DateTimeImmutable());
		$this->entityManager->flush();

		return new UserBadge($account->getUserIdentifier(), fn() => $account);
	}
}
