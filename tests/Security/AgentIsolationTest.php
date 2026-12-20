<?php

namespace App\Tests\Security;

use App\Entity\AgentAccount;
use App\Security\AgentToken;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Liip\TestFixturesBundle\Services\DatabaseTools\AbstractDatabaseTool;
use Override;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

/**
 * The promise behind agent accounts - "it can propose holidays and change nothing else" - checked
 * against every route the application has, not against a list someone has to remember to extend.
 *
 * For every route outside /agent, a request carrying a valid agent token must be answered exactly as
 * the same request without it: the token grants nothing an anonymous caller does not already have.
 * A future /admin endpoint is covered the day it is added.
 *
 * Routes behind the `firebase` firewall are left out: there a bearer token is checked by Firebase, in
 * which an agent token cannot exist, but the test double for it accepts any token as some user, so
 * comparing answers would only test the double.
 */
class AgentIsolationTest extends WebTestCase
{
	/** Values tried, in order, for a route parameter; the first its requirement accepts is used. */
	private const array SAMPLE_VALUES = ['1', 'pl', 'v2', 'fixed', 'fixed-suggestions', 'abc'];

	private const array METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

	private KernelBrowser $client;
	private AbstractDatabaseTool $databaseTool;
	private string $token;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();
		$this->client = static::createClient();
		$this->client->disableReboot();
		$this->databaseTool = static::getContainer()->get(DatabaseToolCollection::class)->get();
		$this->databaseTool->loadFixtures([]);

		$this->token = AgentToken::generate();
		$entityManager = static::getContainer()->get(EntityManagerInterface::class);
		$entityManager->persist(new AgentAccount('isolation', AgentToken::hash($this->token), new DateTimeImmutable()));
		$entityManager->flush();
	}

	#[Override]
	protected function tearDown(): void
	{
		parent::tearDown();
		unset($this->databaseTool);
	}

	public function testAgentTokenOpensNothingOutsideTheAgentPrefix(): void
	{
		$router = static::getContainer()->get(RouterInterface::class);
		$firewalls = static::getContainer()->get('security.firewall.map');
		self::assertInstanceOf(FirewallMap::class, $firewalls);
		$checked = 0;
		foreach ($router->getRouteCollection() as $name => $route) {
			// Skipped by path, not by firewall: an `agent` firewall widened past /agent must fail here.
			if (str_starts_with($route->getPath(), '/agent/') || $route->getPath() === '/agent') {
				continue;
			}
			$path = self::samplePath($route);
			if ($firewalls->getFirewallConfig(Request::create($path))?->getName() === 'firebase') {
				continue;
			}
			$methods = $route->getMethods();
			if ($methods === []) {
				$methods = self::METHODS;
			}
			foreach (array_intersect($methods, self::METHODS) as $method) {
				$anonymous = $this->statusOf($method, $path, null);
				$withToken = $this->statusOf($method, $path, $this->token);
				self::assertSame(
					$anonymous,
					$withToken,
					sprintf('%s %s (route %s) answers an agent token differently than no token', $method, $path, $name)
				);
				$checked++;
			}
		}
		// Guards the walk itself: an empty route collection would pass vacuously.
		self::assertGreaterThan(20, $checked);
	}

	public function testAdminRoutesRedirectAnAgentToTheLogin(): void
	{
		$this->client->request('GET', '/admin', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->token]);

		self::assertResponseRedirects('/');
	}

	private function statusOf(string $method, string $path, ?string $token): int
	{
		$this->client->getCookieJar()->clear();
		$server = ['CONTENT_TYPE' => 'application/json'];
		if ($token !== null) {
			$server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
		}
		$this->client->request($method, $path, server: $server, content: '{}');
		// disableReboot() also skips the gc_collect_cycles() KernelBrowser runs on every reboot; without
		// it the garbage of hundreds of requests piles up and a cold cache runs out of memory_limit.
		gc_collect_cycles();
		return $this->client->getResponse()->getStatusCode();
	}

	private static function samplePath(Route $route): string
	{
		return (string)preg_replace_callback('/\{(!?)(\w+)\}/', function (array $match) use ($route): string {
			$requirement = $route->getRequirement($match[2]);
			if ($requirement === null) {
				return '1';
			}
			foreach (self::SAMPLE_VALUES as $value) {
				if (preg_match('#^(?:' . $requirement . ')$#u', $value) === 1) {
					return $value;
				}
			}
			return '1';
		}, $route->getPath());
	}
}
