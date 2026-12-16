<?php

namespace App\Command\Agent;

use App\Security\AgentToken;
use InvalidArgumentException;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:agent:rotate', description: 'Replaces an agent\'s token; the old one stops working at once')]
class RotateAgentTokenCommand extends AbstractAgentCommand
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

		$token = AgentToken::generate();
		$account->replaceToken(AgentToken::hash($token));
		$this->entityManager->flush();

		$io->success(sprintf('Rotated the token of "%s"; the old one no longer works.', $account->name));
		$io->writeln(sprintf('Token: <info>%s</info>', $token));
		if ($account->disabled) {
			$io->note('The account is still disabled - app:agent:enable turns it back on.');
		}
		return Command::SUCCESS;
	}
}
