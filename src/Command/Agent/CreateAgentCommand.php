<?php

namespace App\Command\Agent;

use App\DTO\AgentLimits;
use App\Enum\AgentLlm;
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
			->addOption('llm', null, InputOption::VALUE_REQUIRED, 'The LLM behind it: ' . self::llmValues(), AgentLlm::OTHER->value)
			->addOption('submissions', null, InputOption::VALUE_REQUIRED, 'Submissions per 12 hours (default 30)')
			->addOption('pending', null, InputOption::VALUE_REQUIRED, 'Unreviewed tiles allowed at once (default 200)')
			->addOption('corrections', null, InputOption::VALUE_REQUIRED, 'Corrections per 12 hours (default 60)')
			->addOption('corrections-pending', null, InputOption::VALUE_REQUIRED, 'Corrections waiting for review at once (default 300)');
	}

	#[Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$name = (string)$input->getArgument('name');
		try {
			$llm = AgentLlm::tryFrom((string)$input->getOption('llm'));
			if ($llm === null) {
				throw new InvalidArgumentException('--llm must be one of: ' . self::llmValues() . '.');
			}
			$limits = new AgentLimits(
				self::limit($input->getOption('submissions'), 'submissions'),
				self::limit($input->getOption('pending'), 'pending'),
				self::limit($input->getOption('corrections'), 'corrections'),
				self::limit($input->getOption('corrections-pending'), 'corrections-pending'),
			);
			$token = $this->manager->create($name, $llm, $limits, null);
		} catch (InvalidArgumentException $exception) {
			$io->error($exception->getMessage());
			return Command::FAILURE;
		}

		$io->success(sprintf('Created agent "%s" (LLM: %s).', $name, $llm->label()));
		$io->writeln(sprintf('Token: <info>%s</info>', $token));
		$io->warning('The token is shown once and is not recoverable - rotate it with app:agent:rotate if it is lost.');
		return Command::SUCCESS;
	}

	private static function llmValues(): string
	{
		return implode(', ', array_column(AgentLlm::cases(), 'value'));
	}
}
