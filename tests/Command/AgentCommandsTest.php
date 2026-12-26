<?php

namespace App\Tests\Command;

use App\Entity\AgentAccount;
use App\Entity\AgentAccountEvent;
use App\Enum\AgentAccountAction;
use App\Enum\AgentLlm;
use App\Repository\AgentAccountRepository;
use App\Security\AgentToken;
use Doctrine\ORM\EntityManagerInterface;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Liip\TestFixturesBundle\Services\DatabaseTools\AbstractDatabaseTool;
use Override;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class AgentCommandsTest extends KernelTestCase
{
	private Application $application;
	private AgentAccountRepository $accounts;
	private AbstractDatabaseTool $databaseTool;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();
		$kernel = self::bootKernel();
		$this->databaseTool = static::getContainer()->get(DatabaseToolCollection::class)->get();
		$this->databaseTool->loadFixtures([]);
		$this->application = new Application($kernel);
		$this->accounts = static::getContainer()->get(AgentAccountRepository::class);
	}

	#[Override]
	protected function tearDown(): void
	{
		parent::tearDown();
		unset($this->databaseTool);
	}

	public function testCreatePrintsATokenOnceAndStoresOnlyItsHash(): void
	{
		$tester = $this->execute('app:agent:create', ['name' => 'dot', '--submissions' => '10']);

		self::assertSame(Command::SUCCESS, $tester->getStatusCode());
		$token = self::token($tester->getDisplay());
		$account = $this->accounts->findOneByName('dot');
		self::assertInstanceOf(AgentAccount::class, $account);
		self::assertSame(AgentToken::hash($token), $account->tokenHash);
		self::assertSame(10, $account->submissionLimit);
		self::assertNull($account->pendingLimit);
		self::assertSame([AgentAccount::ROLE], $account->getRoles());
	}

	public function testCreateTakesAnLlmAndDefaultsToOther(): void
	{
		$this->execute('app:agent:create', ['name' => 'dot']);
		$this->execute('app:agent:create', ['name' => 'claudius', '--llm' => 'claude']);

		self::assertSame(AgentLlm::OTHER, $this->accounts->findOneByName('dot')->llm);
		self::assertSame(AgentLlm::CLAUDE, $this->accounts->findOneByName('claudius')->llm);
		self::assertSame(Command::FAILURE, $this->execute('app:agent:create', ['name' => 'hal', '--llm' => 'hal9000'])->getStatusCode());
	}

	public function testCreateRefusesABadOrTakenName(): void
	{
		self::assertSame(Command::FAILURE, $this->execute('app:agent:create', ['name' => 'Dot Agent'])->getStatusCode());
		$this->execute('app:agent:create', ['name' => 'dot']);
		self::assertSame(Command::FAILURE, $this->execute('app:agent:create', ['name' => 'dot'])->getStatusCode());
	}

	public function testRotateReplacesTheToken(): void
	{
		$old = self::token($this->execute('app:agent:create', ['name' => 'dot'])->getDisplay());
		$new = self::token($this->execute('app:agent:rotate', ['name' => 'dot'])->getDisplay());

		self::assertNotSame($old, $new);
		self::assertNull($this->accounts->findOneByTokenHash(AgentToken::hash($old)));
		self::assertNotNull($this->accounts->findOneByTokenHash(AgentToken::hash($new)));
	}

	public function testCommandsAreRecordedInTheHistoryAsTheCli(): void
	{
		$this->execute('app:agent:create', ['name' => 'dot']);
		$this->execute('app:agent:rotate', ['name' => 'dot']);

		$events = static::getContainer()->get(EntityManagerInterface::class)
			->getRepository(AgentAccountEvent::class)->findBy([], ['id' => 'ASC']);
		self::assertSame(
			[AgentAccountAction::CREATED, AgentAccountAction::ROTATED],
			array_map(fn(AgentAccountEvent $event) => $event->action, $events)
		);
		self::assertNull($events[0]->actor);
	}

	public function testDisableAndEnable(): void
	{
		$this->execute('app:agent:create', ['name' => 'dot']);

		$this->execute('app:agent:disable', ['name' => 'dot']);
		self::assertTrue($this->accounts->findOneByName('dot')?->disabled);

		$this->execute('app:agent:enable', ['name' => 'dot']);
		self::assertFalse($this->accounts->findOneByName('dot')?->disabled);
	}

	public function testLimitsChangeAndReset(): void
	{
		$this->execute('app:agent:create', ['name' => 'dot', '--pending' => '50']);

		$tester = $this->execute('app:agent:limits', ['name' => 'dot', '--submissions' => '5', '--pending' => 'default']);

		self::assertSame(Command::SUCCESS, $tester->getStatusCode());
		$account = $this->accounts->findOneByName('dot');
		self::assertSame(5, $account?->submissionLimit);
		self::assertNull($account?->pendingLimit);
		self::assertSame(Command::FAILURE, $this->execute('app:agent:limits', ['name' => 'dot', '--pending' => '0'])->getStatusCode());
	}

	/**
	 * @param array<string, string> $input
	 */
	private function execute(string $command, array $input): CommandTester
	{
		$tester = new CommandTester($this->application->find($command));
		$tester->execute($input);
		return $tester;
	}

	private static function token(string $display): string
	{
		self::assertSame(1, preg_match('/(' . preg_quote(AgentToken::PREFIX, '/') . '[A-Za-z0-9_-]+)/', $display, $match));
		return $match[1];
	}
}
