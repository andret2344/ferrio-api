<?php

namespace App\Tests\Controller\Agent;

use App\DTO\AgentLimits;
use App\Entity\AdminUser;
use App\Entity\AgentAccount;
use App\Entity\HolidayBlacklistEntry;
use App\Entity\HolidayImportCandidate;
use App\Enum\BlacklistReason;
use App\Security\AgentToken;
use App\Service\Agent\AgentQuota;
use App\Tests\Fixture\AdminUserFixture;
use App\Tests\Fixture\CountryFixture;
use App\Tests\Fixture\FixedHolidayFixture;
use App\Tests\Fixture\FloatingHolidayFixture;
use App\Tests\Fixture\PolishHolidayFixture;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Liip\TestFixturesBundle\Services\DatabaseTools\AbstractDatabaseTool;
use Override;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The stored Polish rows are 01.03 "Dzień Pierwszy Marca", 14.03 "Dzień Liczby Pi" and the floating
 * "Święto Ruchome" (PolishHolidayFixture).
 */
class AgentProposalControllerTest extends WebTestCase
{
	private const string SOURCE = 'https://example.com/swieta';

	private KernelBrowser $client;
	private AbstractDatabaseTool $databaseTool;
	private EntityManagerInterface $entityManager;
	private AgentAccount $agent;
	private string $token;
	private AdminUser $admin;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();

		$this->client = static::createClient();
		$this->client->disableReboot();
		$this->databaseTool = static::getContainer()
			->get(DatabaseToolCollection::class)
			->get();
		$fixtures = $this->databaseTool->loadFixtures([
			AdminUserFixture::class,
			CountryFixture::class,
			FixedHolidayFixture::class,
			FloatingHolidayFixture::class,
			PolishHolidayFixture::class,
		]);
		$this->admin = $fixtures->getReferenceRepository()->getReference(AdminUserFixture::ADMIN, AdminUser::class);
		$this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
		[$this->agent, $this->token] = $this->createAgent('dot');
	}

	#[Override]
	protected function tearDown(): void
	{
		parent::tearDown();
		unset($this->databaseTool);
	}

	public function testRequestWithoutTokenIsRefusedAsJson(): void
	{
		$this->client->request('GET', '/agent/proposals');

		$this->assertJsonUnauthorized('Missing bearer token');
	}

	public function testEmptyBearerCountsAsNoToken(): void
	{
		// What a shell sends when the variable holding the token is not set.
		$this->client->request('GET', '/agent/proposals', server: ['HTTP_AUTHORIZATION' => 'Bearer ']);

		$this->assertJsonUnauthorized('Missing bearer token');
	}

	public function testUnknownTokenIsRefusedAsJson(): void
	{
		$this->client->request('GET', '/agent/proposals', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . AgentToken::generate()]);

		$this->assertJsonUnauthorized('Invalid or disabled token');
		self::assertStringContainsString('invalid_token', (string)$this->client->getResponse()->headers->get('WWW-Authenticate'));
	}

	public function testTokenWithoutThePrefixIsRefusedAsJson(): void
	{
		$this->client->request('GET', '/agent/proposals', server: ['HTTP_AUTHORIZATION' => 'Bearer xyz']);

		$this->assertJsonUnauthorized('Invalid or disabled token');
	}

	public function testTokenInTheQueryStringIsNotRead(): void
	{
		$this->client->request('GET', '/agent/proposals?access_token=' . urlencode($this->token));

		$this->assertJsonUnauthorized('Missing bearer token');
	}

	public function testUnknownPathAnswersJson(): void
	{
		$this->client->request('GET', '/agent/proposal', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->token]);

		self::assertResponseStatusCodeSame(404);
		self::assertSame('application/json', $this->client->getResponse()->headers->get('Content-Type'));
		self::assertSame(['error' => 'Not Found'], json_decode((string)$this->client->getResponse()->getContent(), true));
	}

	public function testWrongMethodAnswersJsonWithTheAllowedOnes(): void
	{
		$this->client->request('DELETE', '/agent/proposals', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->token]);

		self::assertResponseStatusCodeSame(405);
		$response = $this->client->getResponse();
		self::assertSame('application/json', $response->headers->get('Content-Type'));
		self::assertSame(['error' => 'Method Not Allowed'], json_decode((string)$response->getContent(), true));
		self::assertStringContainsString('POST', (string)$response->headers->get('Allow'));
	}

	public function testDisabledAgentIsRefused(): void
	{
		$this->agent->disable(new DateTimeImmutable());
		$this->entityManager->flush();

		$this->submit(['name' => 'Dzień Kota', 'day' => 17, 'month' => 2, 'source_url' => self::SOURCE]);

		// The same answer as an unknown token: a caller cannot tell a disabled account from none.
		$this->assertJsonUnauthorized('Invalid or disabled token');
		self::assertCount(0, $this->tiles());
	}

	public function testAdminSessionDoesNotOpenTheAgentEndpoints(): void
	{
		// With reboots on, the admin travels only as the session cookie, as in a browser - not as the
		// token loginUser also plants in the shared token storage of a kernel that is never rebooted.
		$this->client->enableReboot();
		$this->client->loginUser($this->admin);
		$this->client->request('GET', '/admin/import');
		self::assertResponseIsSuccessful();

		$this->client->request('GET', '/agent/proposals');

		$this->assertJsonUnauthorized('Missing bearer token');
	}

	public function testNewHolidayOpensATileThatShowsTheAgentAndItsSource(): void
	{
		$body = $this->submit(['name' => 'Dzień Kota', 'day' => 17, 'month' => 2, 'source_url' => self::SOURCE]);

		self::assertResponseStatusCodeSame(201);
		self::assertSame('created', $body['verdict']);
		self::assertSame(29, $body['quota']['submissions_left']);
		self::assertSame(1, $body['quota']['pending']);
		$tiles = $this->tiles();
		self::assertCount(1, $tiles);
		self::assertSame(['17.2' => 1], $tiles[0]->dates);

		$this->client->loginUser($this->admin);
		$crawler = $this->client->request('GET', '/admin/import');
		self::assertSame('dot (Other)', $crawler->filter('.inbox-detail-head .bi-robot')->attr('title'));
		self::assertSame('From dot (Other)', $crawler->filter('.inbox-row-icons .bi-robot')->attr('title'));
		self::assertSame(self::SOURCE, $crawler->filter('.import-submitted-sources a')->attr('href'));
	}

	public function testRewordedNameJoinsTheTileAndTheSameAgentCountsItsDateOnce(): void
	{
		$this->submit(['name' => 'Dzień Kota', 'day' => 17, 'month' => 2, 'source_url' => self::SOURCE]);
		$body = $this->submit(['name' => 'Światowy Dzień Kotów', 'day' => 17, 'month' => 2, 'source_url' => 'https://example.org/koty']);

		self::assertResponseStatusCodeSame(200);
		self::assertSame('joined', $body['verdict']);
		self::assertSame('Dzień Kota', $body['matched_name']);
		$this->entityManager->clear();
		$tiles = $this->tiles();
		self::assertCount(1, $tiles);
		self::assertSame(['17.2' => 1], $tiles[0]->dates);
	}

	public function testAnotherAgentsDateCountsAgain(): void
	{
		[, $otherToken] = $this->createAgent('other');
		$this->submit(['name' => 'Dzień Kota', 'day' => 17, 'month' => 2, 'source_url' => self::SOURCE]);
		$this->submit(['name' => 'Dzień Kota', 'day' => 17, 'month' => 2, 'source_url' => self::SOURCE], $otherToken);

		$this->entityManager->clear();
		self::assertSame(['17.2' => 2], $this->tiles()[0]->dates);
	}

	public function testStoredHolidayIsReportedAndNoTileIsMade(): void
	{
		$body = $this->submit(['name' => 'Dzień Liczby Pi', 'day' => 14, 'month' => 3, 'source_url' => self::SOURCE]);

		self::assertResponseStatusCodeSame(200);
		self::assertSame('exists', $body['verdict']);
		self::assertSame('Dzień Liczby Pi', $body['matched_name']);
		self::assertCount(0, $this->tiles());
	}

	public function testRejectedNameIsReportedWithoutTheAdminsComment(): void
	{
		$this->entityManager->persist(new HolidayBlacklistEntry('Dzień Kota', [], BlacklistReason::OTHER, 'private note', new DateTimeImmutable()));
		$this->entityManager->flush();

		$body = $this->submit(['name' => 'Światowy Dzień Kotów', 'day' => 17, 'month' => 2, 'source_url' => self::SOURCE]);

		self::assertResponseStatusCodeSame(200);
		self::assertSame('rejected', $body['verdict']);
		self::assertArrayNotHasKey('matched_name', $body);
		self::assertStringNotContainsString('private note', (string)$this->client->getResponse()->getContent());
		self::assertCount(0, $this->tiles());
	}

	/**
	 * @return iterable<string, array{array<string, mixed>, string}>
	 */
	public static function invalidProposals(): iterable
	{
		$valid = ['name' => 'Dzień Kota', 'day' => 17, 'month' => 2, 'source_url' => self::SOURCE];
		yield 'missing source' => [array_diff_key($valid, ['source_url' => true]), 'source_url'];
		yield 'javascript url' => [['source_url' => 'javascript:alert(1)'] + $valid, 'source_url'];
		yield 'ftp url' => [['source_url' => 'ftp://example.com/x'] + $valid, 'source_url'];
		yield 'url with credentials' => [['source_url' => 'https://user:pass@example.com/'] + $valid, 'source_url'];
		yield 'no such date' => [['day' => 31] + $valid, 'day'];
		yield 'day as a string' => [['day' => '17'] + $valid, 'day'];
		yield 'newline in the name' => [['name' => "Dzień Kota\nDzień Psa"] + $valid, 'name'];
		yield 'invisible character in the name' => [['name' => "Dzień\u{200B}Kota"] + $valid, 'name'];
		yield 'name without letters' => [['name' => '12345'] + $valid, 'name'];
		yield 'name too long' => [['name' => str_repeat('a', 121)] + $valid, 'name'];
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('invalidProposals')]
	public function testInvalidProposalIsRefusedAndNotCounted(array $payload, string $field): void
	{
		$body = $this->submit($payload);

		self::assertResponseStatusCodeSame(422);
		self::assertStringStartsWith($field . ':', $body['error']);
		self::assertCount(0, $this->tiles());
		$list = $this->list();
		self::assertSame(0, $list['total']);
	}

	public function testLeapDayIsADate(): void
	{
		$this->submit(['name' => 'Dzień Przestępny', 'day' => 29, 'month' => 2, 'source_url' => self::SOURCE]);

		self::assertResponseStatusCodeSame(201);
	}

	public function testSubmissionLimitAnswers429WithRetryAfter(): void
	{
		$this->agent->setLimits(new AgentLimits(submissions: 2));
		$this->entityManager->flush();

		$this->submit(['name' => 'Dzień Kota', 'day' => 17, 'month' => 2, 'source_url' => self::SOURCE]);
		// Joining a tile is accepted too, so it counts.
		$this->submit(['name' => 'Dzień Kota', 'day' => 17, 'month' => 2, 'source_url' => self::SOURCE]);
		$this->submit(['name' => 'Dzień Psa', 'day' => 1, 'month' => 7, 'source_url' => self::SOURCE]);

		self::assertResponseStatusCodeSame(429);
		$retryAfter = (int)$this->client->getResponse()->headers->get('Retry-After');
		self::assertGreaterThan(12 * 3600 - 60, $retryAfter);
		self::assertLessThanOrEqual(12 * 3600, $retryAfter);
		self::assertCount(1, $this->tiles());
	}

	public function testExistsDoesNotUseUpTheLimit(): void
	{
		$this->agent->setLimits(new AgentLimits(submissions: 1));
		$this->entityManager->flush();

		$this->submit(['name' => 'Dzień Liczby Pi', 'day' => 14, 'month' => 3, 'source_url' => self::SOURCE]);
		$body = $this->submit(['name' => 'Dzień Liczby Pi', 'day' => 14, 'month' => 3, 'source_url' => self::SOURCE]);
		self::assertSame('exists', $body['verdict']);
		self::assertSame(1, $body['quota']['submissions_left']);

		$body = $this->submit(['name' => 'Dzień Kota', 'day' => 17, 'month' => 2, 'source_url' => self::SOURCE]);

		self::assertResponseStatusCodeSame(201);
		self::assertSame(0, $body['quota']['submissions_left']);
	}

	public function testRunawayBackstopStopsAnAgentLoopingOnDuplicates(): void
	{
		$this->agent->setLimits(new AgentLimits(submissions: 1));
		$this->entityManager->flush();

		for ($i = 0; $i < AgentQuota::RUNAWAY_FACTOR; $i++) {
			$this->submit(['name' => 'Dzień Liczby Pi', 'day' => 14, 'month' => 3, 'source_url' => self::SOURCE]);
			self::assertResponseStatusCodeSame(200);
		}
		$body = $this->submit(['name' => 'Dzień Kota', 'day' => 17, 'month' => 2, 'source_url' => self::SOURCE]);

		self::assertResponseStatusCodeSame(429);
		self::assertStringStartsWith('Request limit reached', $body['error']);
		self::assertNotNull($this->client->getResponse()->headers->get('Retry-After'));
		self::assertCount(0, $this->tiles());
	}

	public function testFullReviewQueueStopsTheAgent(): void
	{
		$this->agent->setLimits(new AgentLimits(pending: 1));
		$this->entityManager->flush();

		$this->submit(['name' => 'Dzień Kota', 'day' => 17, 'month' => 2, 'source_url' => self::SOURCE]);
		$body = $this->submit(['name' => 'Dzień Psa', 'day' => 1, 'month' => 7, 'source_url' => self::SOURCE]);

		self::assertResponseStatusCodeSame(429);
		self::assertStringContainsString('queue full', $body['error']);
		self::assertCount(1, $this->tiles());
	}

	public function testListShowsOnlyOwnProposalsWithTheirFate(): void
	{
		[, $otherToken] = $this->createAgent('other');
		$this->submit(['name' => 'Dzień Kota', 'day' => 17, 'month' => 2, 'source_url' => self::SOURCE]);
		$this->submit(['name' => 'Dzień Psa', 'day' => 1, 'month' => 7, 'source_url' => self::SOURCE]);
		$this->submit(['name' => 'Dzień Liczby Pi', 'day' => 14, 'month' => 3, 'source_url' => self::SOURCE]);
		$this->submit(['name' => 'Dzień Chomika', 'day' => 5, 'month' => 5, 'source_url' => self::SOURCE], $otherToken);

		// The admin rejects one tile and drops another.
		foreach ($this->tiles() as $tile) {
			if ($tile->name === 'Dzień Kota') {
				$this->entityManager->persist(new HolidayBlacklistEntry($tile->name, $tile->dates, BlacklistReason::OTHER, 'no', new DateTimeImmutable()));
				$this->entityManager->remove($tile);
			}
			if ($tile->name === 'Dzień Psa') {
				$this->entityManager->remove($tile);
			}
		}
		$this->entityManager->flush();

		$list = $this->list();

		self::assertSame(3, $list['total']);
		$statuses = [];
		foreach ($list['proposals'] as $proposal) {
			$statuses[$proposal['name']] = [$proposal['verdict'], $proposal['status']];
		}
		self::assertSame([
			'Dzień Liczby Pi' => ['exists', 'added'],
			'Dzień Psa' => ['created', 'removed'],
			'Dzień Kota' => ['created', 'rejected'],
		], $statuses);
	}

	public function testPendingProposalStaysPending(): void
	{
		$this->submit(['name' => 'Dzień Kota', 'day' => 17, 'month' => 2, 'source_url' => self::SOURCE]);

		$list = $this->list();

		self::assertSame('pending', $list['proposals'][0]['status']);
		self::assertSame(self::SOURCE, $list['proposals'][0]['source_url']);
	}

	private function assertJsonUnauthorized(string $errorStart): void
	{
		self::assertResponseStatusCodeSame(401);
		$response = $this->client->getResponse();
		self::assertSame('application/json', $response->headers->get('Content-Type'));
		self::assertStringStartsWith('Bearer realm="agent"', (string)$response->headers->get('WWW-Authenticate'));
		$body = json_decode((string)$response->getContent(), true);
		self::assertIsArray($body);
		self::assertStringStartsWith($errorStart, (string)($body['error'] ?? ''));
	}

	/**
	 * @return array{AgentAccount, string}
	 */
	private function createAgent(string $name): array
	{
		$token = AgentToken::generate();
		$agent = new AgentAccount($name, AgentToken::hash($token), new DateTimeImmutable());
		$this->entityManager->persist($agent);
		$this->entityManager->flush();
		return [$agent, $token];
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	private function submit(array $payload, ?string $token = null): array
	{
		$this->client->request(
			'POST',
			'/agent/proposals',
			server: [
				'HTTP_AUTHORIZATION' => 'Bearer ' . ($token ?? $this->token),
				'CONTENT_TYPE' => 'application/json',
			],
			content: (string)json_encode($payload)
		);
		return (array)json_decode((string)$this->client->getResponse()->getContent(), true);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function list(): array
	{
		$this->client->request('GET', '/agent/proposals', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->token]);
		self::assertResponseIsSuccessful();
		return (array)json_decode((string)$this->client->getResponse()->getContent(), true);
	}

	/**
	 * @return list<HolidayImportCandidate>
	 */
	private function tiles(): array
	{
		return $this->entityManager->getRepository(HolidayImportCandidate::class)->findAll();
	}
}
