<?php

namespace App\Command\Agent;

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

#[AsCommand(name: 'app:agent:limits', description: 'Shows or changes an agent\'s submission and pending-review limits')]
class AgentLimitsCommand extends AbstractAgentCommand
{
	#[Override]
	protected function configure(): void
	{
		$this
			->addArgument('name', InputArgument::REQUIRED, 'The agent account')
			->addOption('submissions', null, InputOption::VALUE_REQUIRED, 'Accepted submissions per 12 hours, or "default"')
			->addOption('pending', null, InputOption::VALUE_REQUIRED, 'Unreviewed tiles allowed at once, or "default"');
	}

	#[Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		try {
			$account = $this->account((string)$input->getArgument('name'));
			$submissions = $account->submissionLimit;
			if ($input->getOption('submissions') !== null) {
				$submissions = self::limit($input->getOption('submissions'), 'submissions');
			}
			$pending = $account->pendingLimit;
			if ($input->getOption('pending') !== null) {
				$pending = self::limit($input->getOption('pending'), 'pending');
			}
		} catch (InvalidArgumentException $exception) {
			$io->error($exception->getMessage());
			return Command::FAILURE;
		}
		$account->setLimits($submissions, $pending);
		$this->entityManager->flush();

		$io->writeln(sprintf(
			'"%s": %d accepted submissions per 12 hours%s, %d pending%s.',
			$account->name,
			$submissions ?? AgentQuota::DEFAULT_SUBMISSIONS,
			self::defaultMark($submissions),
			$pending ?? AgentQuota::DEFAULT_PENDING,
			self::defaultMark($pending)
		));
		return Command::SUCCESS;
	}

	private static function defaultMark(?int $limit): string
	{
		if ($limit === null) {
			return ' (default)';
		}
		return '';
	}
}
