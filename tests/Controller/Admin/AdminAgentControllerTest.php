<?php

namespace App\Tests\Controller\Admin;

use App\Entity\AdminUser;
use App\Entity\AgentAccount;
use App\Entity\AgentAccountEvent;
use App\Enum\AgentAccountAction;
use App\Enum\AgentLlm;
use App\Security\AgentToken;
use App\Tests\Fixture\AdminUserFixture;
use Doctrine\ORM\EntityManagerInterface;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Liip\TestFixturesBundle\Services\DatabaseTools\AbstractDatabaseTool;
use Override;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * People → Agents and Stats → Agents: the password asked again before a token is minted, the token
 * shown once and never cached, the history of every change, and the stats page rendering.
 */
class AdminAgentControllerTest extends WebTestCase
{
	private const string PASSWORD = 'correct horse battery staple';

	private KernelBrowser $client;
	private AbstractDatabaseTool $databaseTool;
	private EntityManagerInterface $entityManager;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();
		$this->client = static::createClient();
		$this->client->disableReboot();
		$this->databaseTool = static::getContainer()->get(DatabaseToolCollection::class)->get();
		$this->databaseTool->loadFixtures([AdminUserFixture::class]);
		$this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
		$admin = $this->entityManager->getRepository(AdminUser::class)->findOneBy([]);
		$hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
		$admin->setPassword($hasher->hashPassword($admin, self::PASSWORD));
		$this->entityManager->flush();
		$this->client->loginUser($admin);
	}

	#[Override]
	protected function tearDown(): void
	{
		parent::tearDown();
		unset($this->databaseTool);
	}

	public function testPageListsAgentsAndHistory(): void
	{
		$this->postJson('/admin/agents/create', ['name' => 'dot', 'llm' => 'claude', 'password' => self::PASSWORD]);

		$crawler = $this->client->request('GET', '/admin/agents');

		self::assertResponseIsSuccessful();
		self::assertCount(1, $crawler->filter('[data-agent-row]'));
		self::assertStringContainsString('admin created dot', preg_replace('/\s+/', ' ', $crawler->filter('.agents-history-list')->text()));
	}

	public function testCreateNeedsThePasswordAndShowsTheTokenOnceWithoutCaching(): void
	{
		$this->postJson('/admin/agents/create', ['name' => 'dot', 'llm' => 'claude', 'password' => 'wrong']);
		self::assertResponseStatusCodeSame(403);
		self::assertNull($this->agent('dot'));

		$this->postJson('/admin/agents/create', ['name' => 'dot', 'llm' => 'claude', 'submissions' => '5', 'pending' => '', 'password' => self::PASSWORD]);

		self::assertResponseStatusCodeSame(201);
		self::assertStringContainsString('no-store', (string)$this->client->getResponse()->headers->get('Cache-Control'));
		$token = $this->json()['token'];
		$agent = $this->agent('dot');
		self::assertSame(AgentToken::hash($token), $agent->tokenHash);
		self::assertSame(5, $agent->submissionLimit);
		self::assertNull($agent->pendingLimit);
		$event = $this->events()[0];
		self::assertSame(AgentAccountAction::CREATED, $event->action);
		self::assertSame('admin', $event->actor);
	}

	public function testRotateReplacesTheTokenAndIsRecorded(): void
	{
		$this->postJson('/admin/agents/create', ['name' => 'dot', 'llm' => 'claude', 'password' => self::PASSWORD]);
		$old = $this->json()['token'];
		$id = $this->agent('dot')->id;

		$this->postJson('/admin/agents/' . $id . '/rotate', ['password' => self::PASSWORD]);

		self::assertResponseIsSuccessful();
		$new = $this->json()['token'];
		self::assertNotSame($old, $new);
		$this->entityManager->clear();
		self::assertSame(AgentToken::hash($new), $this->agent('dot')->tokenHash);
		self::assertSame(AgentAccountAction::ROTATED, $this->events()[0]->action);
	}

	public function testFiveWrongPasswordsSignTheAdminOut(): void
	{
		for ($attempt = 1; $attempt < 5; $attempt++) {
			$this->postJson('/admin/agents/create', ['name' => 'dot', 'llm' => 'claude', 'password' => 'wrong']);
			self::assertResponseStatusCodeSame(403);
		}
		$this->postJson('/admin/agents/create', ['name' => 'dot', 'llm' => 'claude', 'password' => 'wrong']);

		self::assertResponseStatusCodeSame(401);
		self::assertTrue($this->json()['signed_out']);
		$this->client->request('GET', '/admin/agents');
		self::assertResponseRedirects('http://localhost/');
	}

	public function testDisableEnableAndLimitsNeedNoPasswordAndAreRecorded(): void
	{
		$this->postJson('/admin/agents/create', ['name' => 'dot', 'llm' => 'claude', 'password' => self::PASSWORD]);
		$id = $this->agent('dot')->id;

		$this->postJson('/admin/agents/' . $id . '/disable', []);
		self::assertResponseIsSuccessful();
		$this->postJson('/admin/agents/' . $id . '/enable', []);
		$limits = ['submissions' => '12', 'pending' => '40', 'corrections' => '7', 'corrections_pending' => ''];
		$this->postJson('/admin/agents/' . $id . '/limits', $limits);
		$this->postJson('/admin/agents/' . $id . '/limits', $limits);

		$this->entityManager->clear();
		$agent = $this->agent('dot');
		self::assertFalse($agent->disabled);
		self::assertSame(12, $agent->submissionLimit);
		self::assertSame(7, $agent->correctionLimit);
		self::assertNull($agent->correctionPendingLimit);
		$actions = array_map(fn(AgentAccountEvent $event) => $event->action, $this->events());
		// Newest first; the second, unchanged limits request records nothing.
		self::assertSame([AgentAccountAction::LIMITS, AgentAccountAction::ENABLED, AgentAccountAction::DISABLED, AgentAccountAction::CREATED], $actions);
	}

	public function testCreateNeedsAnLlmChosen(): void
	{
		foreach ([[], ['llm' => ''], ['llm' => 'hal9000']] as $llm) {
			$this->postJson('/admin/agents/create', ['name' => 'dot', 'password' => self::PASSWORD, ...$llm]);
			self::assertResponseStatusCodeSame(422);
			self::assertNull($this->agent('dot'));
		}
	}

	public function testLlmCanBeChangedIsRecordedOnceAndPicksTheIcon(): void
	{
		$this->postJson('/admin/agents/create', ['name' => 'dot', 'llm' => 'claude', 'password' => self::PASSWORD]);
		$id = $this->agent('dot')->id;

		$this->postJson('/admin/agents/' . $id . '/llm', ['llm' => 'gemini']);
		self::assertResponseIsSuccessful();
		$this->postJson('/admin/agents/' . $id . '/llm', ['llm' => 'gemini']);
		$this->postJson('/admin/agents/' . $id . '/llm', ['llm' => 'hal9000']);
		self::assertResponseStatusCodeSame(422);

		$this->entityManager->clear();
		self::assertSame(AgentLlm::GEMINI, $this->agent('dot')->llm);
		$actions = array_map(fn(AgentAccountEvent $event) => $event->action, $this->events());
		self::assertSame([AgentAccountAction::LLM, AgentAccountAction::CREATED], $actions);
		$crawler = $this->client->request('GET', '/admin/agents');
		self::assertSame('dot (Gemini)', $crawler->filter('[data-agent-row] .bi-stars')->attr('title'));
		$history = preg_replace('/\s+/', ' ', $crawler->filter('.agents-history-list')->text());
		self::assertStringContainsString('admin changed the LLM of dot (Gemini)', $history);
	}

	public function testActionsNeedTheCsrfToken(): void
	{
		$this->client->request('POST', '/admin/agents/create', [], [], ['CONTENT_TYPE' => 'application/json'],
			(string)json_encode(['name' => 'dot', 'llm' => 'claude', 'password' => self::PASSWORD, '_token' => 'forged']));

		self::assertResponseStatusCodeSame(400);
		self::assertNull($this->agent('dot'));
	}

	public function testStatsPageRenders(): void
	{
		$this->postJson('/admin/agents/create', ['name' => 'dot', 'llm' => 'claude', 'password' => self::PASSWORD]);

		$crawler = $this->client->request('GET', '/admin/stats/agents?days=0&agent=dot');

		self::assertResponseIsSuccessful();
		self::assertStringContainsString('dot', $crawler->filter('table')->last()->text());
	}

	private function agent(string $name): ?AgentAccount
	{
		return $this->entityManager->getRepository(AgentAccount::class)->findOneBy(['name' => $name]);
	}

	/**
	 * @return list<AgentAccountEvent> newest first
	 */
	private function events(): array
	{
		return $this->entityManager->getRepository(AgentAccountEvent::class)->findBy([], ['id' => 'DESC']);
	}

	/**
	 * The token is session-bound, so it is read from the page this client rendered.
	 *
	 * @param array<string, mixed> $body
	 */
	private function postJson(string $url, array $body): void
	{
		$crawler = $this->client->request('GET', '/admin/agents');
		$token = $crawler->filter('[data-agents-page]')->attr('data-csrf-token');
		$this->client->request('POST', $url, [], [], ['CONTENT_TYPE' => 'application/json'], (string)json_encode([...$body, '_token' => $token]));
	}

	/**
	 * @return array<string, mixed>
	 */
	private function json(): array
	{
		return (array)json_decode((string)$this->client->getResponse()->getContent(), true);
	}
}
