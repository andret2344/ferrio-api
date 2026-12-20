<?php

namespace App\Command\Agent;

use App\Entity\AgentAccount;
use App\Repository\AgentAccountRepository;
use App\Service\Agent\AgentAccountManager;
use InvalidArgumentException;
use Symfony\Component\Console\Command\Command;

/**
 * Shared by the `app:agent:*` commands. They change accounts through AgentAccountManager, as the panel
 * (People → Agents) does, so the history records them too - as done from the CLI.
 */
abstract class AbstractAgentCommand extends Command
{
	public function __construct(
		protected readonly AgentAccountManager    $manager,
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
