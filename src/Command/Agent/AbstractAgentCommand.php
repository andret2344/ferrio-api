<?php

namespace App\Command\Agent;

use App\Entity\AgentAccount;
use App\Repository\AgentAccountRepository;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Symfony\Component\Console\Command\Command;

/**
 * Shared by the `app:agent:*` commands - the only way to manage agent accounts; there is no page for
 * it in the panel, so no panel endpoint can mint or widen an agent.
 */
abstract class AbstractAgentCommand extends Command
{
	/** Lower-case and short: the name is shown on every tile the agent contributes to. */
	protected const string NAME_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,63}$/';

	public function __construct(
		protected readonly EntityManagerInterface $entityManager,
		protected readonly AgentAccountRepository $accounts,
	)
	{
		parent::__construct();
	}

	protected function account(string $name): AgentAccount
	{
		$account = $this->accounts->findOneByName($name);
		if ($account === null) {
			throw new InvalidArgumentException(sprintf('No agent account "%s".', $name));
		}
		return $account;
	}

	/**
	 * @return int|null the option as a positive limit, or null for "use the default"
	 */
	protected static function limit(mixed $value, string $option): ?int
	{
		if ($value === null || $value === 'default') {
			return null;
		}
		$limit = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		if ($limit === false) {
			throw new InvalidArgumentException(sprintf('--%s must be a positive integer or "default".', $option));
		}
		return $limit;
	}
}
