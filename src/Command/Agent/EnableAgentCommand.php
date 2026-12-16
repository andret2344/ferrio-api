<?php

namespace App\Command\Agent;

use InvalidArgumentException;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:agent:enable', description: 'Accepts a disabled agent\'s current token again')]
class EnableAgentCommand extends AbstractAgentCommand
{
	#[Override]
	protected function configure(): void
	{
		$this->addArgument('name', InputArgument::REQUIRED, 'The agent account');
	}

	#[Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		try {
			$account = $this->account((string)$input->getArgument('name'));
		} catch (InvalidArgumentException $exception) {
			$io->error($exception->getMessage());
			return Command::FAILURE;
		}
		$account->enable();
		$this->entityManager->flush();
		$io->success(sprintf('Enabled "%s".', $account->name));
		return Command::SUCCESS;
	}
}
