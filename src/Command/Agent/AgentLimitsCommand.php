<?php

namespace App\Command\Agent;

use App\DTO\AgentLimits;
use App\Service\Agent\AgentQuota;
use InvalidArgumentException;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:agent:limits', description: 'Shows or changes an agent\'s submission, correction and pending-review limits')]
class AgentLimitsCommand extends AbstractAgentCommand
{
	/** Option name => [AgentLimits property, default, what it counts]. */
	private const array LIMITS = [
		'submissions' => ['submissions', AgentQuota::DEFAULT_SUBMISSIONS, 'accepted proposals per 12 hours'],
		'pending' => ['pending', AgentQuota::DEFAULT_PENDING, 'proposals pending'],
		'corrections' => ['corrections', AgentQuota::DEFAULT_CORRECTIONS, 'corrections per 12 hours'],
		'corrections-pending' => ['correctionsPending', AgentQuota::DEFAULT_CORRECTIONS_PENDING, 'corrections pending'],
	];

	#[Override]
	protected function configure(): void
	{
		$this->addArgument('name', InputArgument::REQUIRED, 'The agent account');
		foreach (self::LIMITS as $option => [, , $what]) {
			$this->addOption($option, null, InputOption::VALUE_REQUIRED, ucfirst($what) . ', or "default"');
		}
	}

	#[Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		try {
			$account = $this->account((string)$input->getArgument('name'));
			$values = [];
			foreach (self::LIMITS as $option => [$property]) {
				$values[$property] = $account->limits->{$property};
				if ($input->getOption($option) !== null) {
					$values[$property] = self::limit($input->getOption($option), $option);
				}
			}
			$this->manager->setLimits($account, new AgentLimits(...$values), null);
		} catch (InvalidArgumentException $exception) {
			$io->error($exception->getMessage());
			return Command::FAILURE;
		}

		$parts = [];
		foreach (self::LIMITS as [$property, $default, $what]) {
			$value = $account->limits->{$property};
			$mark = '';
			if ($value === null) {
				$mark = ' (default)';
			}
			$parts[] = sprintf('%d %s%s', $value ?? $default, $what, $mark);
		}
		$io->writeln(sprintf('"%s": %s.', $account->name, implode(', ', $parts)));
		return Command::SUCCESS;
	}
}
