<?php

namespace App\Service\Agent;

use App\DTO\AgentLimits;
use App\Entity\AgentAccount;
use App\Entity\AgentAccountEvent;
use App\Enum\AgentAccountAction;
use App\Enum\AgentLlm;
use App\Repository\AgentAccountRepository;
use App\Security\AgentToken;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;

/**
 * Every change to an agent account, from the panel (People → Agents) or the CLI (`app:agent:*`), and
 * the history entry that goes with it. Going through here is what keeps the history complete.
 *
 * `$actor` is the admin's username, or null for the CLI.
 */
class AgentAccountManager
{
	/** Lower-case and short: the name is shown on every tile the agent contributes to. */
	public const string NAME_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,63}$/';

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly AgentAccountRepository $accounts,
	)
	{
	}

	/**
	 * @return string the token, the only time it exists in plain text
	 * @throws InvalidArgumentException for a bad or taken name
	 */
	public function create(string $name, AgentLlm $llm, AgentLimits $limits, ?string $actor): string
	{
		if (preg_match(self::NAME_PATTERN, $name) !== 1) {
			throw new InvalidArgumentException('The name must be lower-case letters, digits, "-" or "_", at most 64 characters.');
		}
		if ($this->accounts->findOneByName($name) !== null) {
			throw new InvalidArgumentException(sprintf('An agent account "%s" already exists.', $name));
		}
		self::checkLimits($limits);
		$token = AgentToken::generate();
		$now = new DateTimeImmutable();
		$account = new AgentAccount($name, AgentToken::hash($token), $now);
		$account->setLlm($llm);
		$account->setLimits($limits);
		$this->entityManager->persist($account);
		$this->log($account, AgentAccountAction::CREATED, $actor, [...self::limitDetails($account), 'llm' => $llm->value], $now);
		$this->entityManager->flush();
		return $token;
	}

	/**
	 * Replaces the token; the old one stops working at once.
	 *
	 * @return string the new token, the only time it exists in plain text
	 */
	public function rotate(AgentAccount $account, ?string $actor): string
	{
		$token = AgentToken::generate();
		$account->replaceToken(AgentToken::hash($token));
		$this->log($account, AgentAccountAction::ROTATED, $actor, null, new DateTimeImmutable());
		$this->entityManager->flush();
		return $token;
	}

	public function disable(AgentAccount $account, ?string $actor): void
	{
		if ($account->disabled) {
			return;
		}
		$now = new DateTimeImmutable();
		$account->disable($now);
		$this->log($account, AgentAccountAction::DISABLED, $actor, null, $now);
		$this->entityManager->flush();
	}

	public function enable(AgentAccount $account, ?string $actor): void
	{
		if (!$account->disabled) {
			return;
		}
		$account->enable();
		$this->log($account, AgentAccountAction::ENABLED, $actor, null, new DateTimeImmutable());
		$this->entityManager->flush();
	}

	/**
	 * Null for a limit means the default (AgentQuota). Recorded only when something changed.
	 *
	 * @throws InvalidArgumentException for a limit below 1
	 */
	public function setLimits(AgentAccount $account, AgentLimits $limits, ?string $actor): void
	{
		self::checkLimits($limits);
		if ($account->limits->equals($limits)) {
			return;
		}
		$account->setLimits($limits);
		$this->log($account, AgentAccountAction::LIMITS, $actor, self::limitDetails($account), new DateTimeImmutable());
		$this->entityManager->flush();
	}

	/**
	 * Recorded only when it changed. Everything the agent sent before shows the new icon too.
	 */
	public function setLlm(AgentAccount $account, AgentLlm $llm, ?string $actor): void
	{
		if ($account->llm === $llm) {
			return;
		}
		$account->setLlm($llm);
		$this->log($account, AgentAccountAction::LLM, $actor, ['llm' => $llm->value], new DateTimeImmutable());
		$this->entityManager->flush();
	}

	/**
	 * @return list<AgentAccountEvent> newest first
	 */
	public function history(int $limit = 50): array
	{
		return $this->entityManager->getRepository(AgentAccountEvent::class)
			->findBy([], ['createdAt' => 'DESC', 'id' => 'DESC'], $limit);
	}

	/**
	 * @param array<string, int|string|null>|null $details
	 */
	private function log(AgentAccount $account, AgentAccountAction $action, ?string $actor, ?array $details, DateTimeImmutable $at): void
	{
		$this->entityManager->persist(new AgentAccountEvent($account, $action, $actor, $details, $at));
	}

	/**
	 * @return array{submissions: int|null, pending: int|null}
	 */
	private static function limitDetails(AgentAccount $account): array
	{
		return $account->limits->toArray();
	}

	private static function checkLimits(AgentLimits $limits): void
	{
		foreach ($limits->toArray() as $limit) {
			if ($limit !== null && $limit < 1) {
				throw new InvalidArgumentException('A limit must be a positive number, or the default.');
			}
		}
	}
}
