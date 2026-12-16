<?php

namespace App\Command\Agent;

use App\Entity\AgentAccount;
use App\Security\AgentToken;
use DateTimeImmutable;
use InvalidArgumentException;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:agent:create', description: 'Creates an AI agent account that may only propose holidays, and prints its token once')]
class CreateAgentCommand extends AbstractAgentCommand
{
	#[Override]
	protected function configure(): void
	{
		$this
			->addArgument('name', InputArgument::REQUIRED, 'Lower-case name shown on the tiles, e.g. "dot"')
			->addOption('submissions', null, InputOption::VALUE_REQUIRED, 'Submissions per 12 hours (default 30)')
			->addOption('pending', null, InputOption::VALUE_REQUIRED, 'Unreviewed tiles allowed at once (default 200)');
	}

	#[Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$name = (string)$input->getArgument('name');
		try {
			if (preg_match(self::NAME_PATTERN, $name) !== 1) {
				throw new InvalidArgumentException('The name must be lower-case letters, digits, "-" or "_", at most 64 characters.');
			}
			if ($this->accounts->findOneByName($name) !== null) {
				throw new InvalidArgumentException(sprintf('An agent account "%s" already exists.', $name));
			}
			$submissions = self::limit($input->getOption('submissions'), 'submissions');
			$pending = self::limit($input->getOption('pending'), 'pending');
		} catch (InvalidArgumentException $exception) {
			$io->error($exception->getMessage());
			return Command::FAILURE;
		}

		$token = AgentToken::generate();
		$account = new AgentAccount($name, AgentToken::hash($token), new DateTimeImmutable());
		$account->setLimits($submissions, $pending);
		$this->entityManager->persist($account);
		$this->entityManager->flush();

		$io->success(sprintf('Created agent "%s".', $name));
		$io->writeln(sprintf('Token: <info>%s</info>', $token));
		$io->warning('The token is shown once and is not recoverable - rotate it with app:agent:rotate if it is lost.');
		return Command::SUCCESS;
	}
}
