<?php

namespace App\Controller\Admin;

use App\Entity\Country;
use App\Enum\Algorithm;
use App\Http\JsonBody;
use App\Service\AlgorithmResolver;
use App\Service\GeneratedTextGuard;
use App\Service\Generator\AnthropicFailure;
use App\Service\Generator\AnthropicMessages;
use App\Service\Generator\DescriptionWriter;
use App\Service\Generator\FactFinder;
use App\Service\Generator\PromptTemplates;
use App\Service\Generator\TaggedAnswer;
use App\Service\PlainPunctuation;
use App\Service\WebSearchResults;
use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

/**
 * The AI buttons of the holiday page. A description takes two requests, as one would outlive the web
 * server's time limit: /generate/facts finds confirmed facts, then /generate writes from them. The
 * page keeps the facts, so every language is written from the same ones and pays for the search once.
 */
#[Route('/admin/api')]
class GenerateDescriptionController extends AbstractController
{
	/** For a translated name only; a description's searches are FactFinder's. */
	private const array NAME_SEARCH_TOOL = ['type' => 'web_search_20260209', 'name' => 'web_search', 'max_uses' => 3];

	private const int NAME_SECONDS = 180;

	/** Bounds what a pasted Polish description adds to the prompt; a generated one is far shorter. */
	private const int MAX_SOURCE_DESCRIPTION_LENGTH = 4000;

	/** Bound what the page may send back as facts; FactFinder returns far less. */
	private const int MAX_FACTS = 40;
	private const int MAX_FACT_LENGTH = 1500;

	/** Fewer than the pages FactFinder may open, so that some are left for what its search finds. */
	private const int MAX_SAVED_URLS = 3;

	/** Anthropic's web fetch refuses a longer address, and a refused one still uses up a fetch. */
	private const int MAX_URL_LENGTH = 250;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly AlgorithmResolver      $algorithmResolver,
		private readonly AnthropicMessages      $anthropic,
		private readonly FactFinder             $factFinder,
		private readonly DescriptionWriter      $descriptionWriter,
		private readonly PromptTemplates        $prompts,
	)
	{
	}

	#[Route('/generate/facts', name: 'admin_generate_facts', methods: ['POST'])]
	public function facts(Request $request): JsonResponse
	{
		$data = JsonBody::of($request) ?? [];
		$vars = $this->holiday($data, true);
		if ($vars === null) {
			return $this->incomplete();
		}
		return $this->answer($request, fn() => $this->factFinder->find($vars, self::savedUrlsOf($data['source_urls'] ?? null)));
	}

	#[Route('/generate', name: 'admin_generate', methods: ['POST'])]
	public function generate(Request $request): JsonResponse
	{
		$data = JsonBody::of($request) ?? [];
		$type = $data['type'] ?? null;
		if (!in_array($type, ['name', 'description'], true)) {
			$type = 'description_pl';
		}
		if ($type !== 'name') {
			// It would be a second, unconfirmed source beside the facts.
			unset($data['source_description']);
		}
		$vars = $this->holiday($data, $type === 'description_pl');
		if ($vars === null) {
			return $this->incomplete();
		}
		if ($type === 'name') {
			return $this->answer($request, fn() => $this->translateName($vars));
		}

		$facts = self::factsOf($data['facts'] ?? null);
		if ($facts === []) {
			return $this->json(['error' => 'A description is written from facts; find them first.'], 400);
		}
		return $this->answer($request, fn() => $this->descriptionWriter->write($type, $vars, $facts));
	}

	/**
	 * Runs the paid part of a request and turns its failure into `{error}`.
	 *
	 * @param Closure(): array<string, mixed> $work
	 */
	private function answer(Request $request, Closure $work): JsonResponse
	{
		if (!$this->anthropic->isConfigured()) {
			return $this->json(['error' => 'Anthropic API key is not configured.'], 500);
		}
		// Sessions are files locked while open, so a session left open through the minutes Anthropic
		// takes would stall every other request of the admin's browser. Nothing below reads it; the
		// firewall reopens it briefly to store the token when the response goes out.
		$request->getSession()->save();
		try {
			return $this->json($work());
		} catch (AnthropicFailure $failure) {
			return $this->json(['error' => $failure->getMessage()], 502);
		}
	}

	private function incomplete(): JsonResponse
	{
		return $this->json(['error' => 'A name and a date (day and month, or a floating rule) are required.'], 400);
	}

	/**
	 * The holiday as the prompts' placeholders, or null when its name or date is missing.
	 *
	 * @param array<string, mixed> $data the request body
	 * @return array<string, string>|null
	 */
	private function holiday(array $data, bool $isPolish): ?array
	{
		$name = $data['name'] ?? null;
		$date = $this->describeDate($data, $isPolish);
		if ($date === null || !is_string($name) || trim($name) === '') {
			return null;
		}
		$defaultLanguage = 'English';
		if ($isPolish) {
			$defaultLanguage = 'polski';
		}
		return [
			'{name}' => trim($name),
			'{date}' => $date,
			'{language}' => (string)($data['language'] ?? $defaultLanguage),
			'{country}' => $this->countryLabel($data['country'] ?? null, $isPolish),
			'{source}' => $this->sourceContext($data),
		];
	}

	/**
	 * @param array<string, string> $vars
	 * @return array{result: string}
	 */
	private function translateName(array $vars): array
	{
		$content = $this->anthropic->ask(
			'name',
			$this->prompts->load('name_system'),
			[['role' => 'user', 'content' => $this->prompts->load('name_user', $vars)]],
			'low',
			self::NAME_SECONDS,
			[self::NAME_SEARCH_TOOL]
		);
		$name = TaggedAnswer::of(AnthropicMessages::text($content)) |> PlainPunctuation::apply(...);
		if ($name === '') {
			throw new AnthropicFailure('The model returned no text.');
		}
		$problem = GeneratedTextGuard::problem($name);
		if ($problem === null && str_contains($name, "\n")) {
			$problem = 'The model returned more than a name. Try again.';
		}
		if ($problem !== null) {
			throw new AnthropicFailure($problem);
		}
		return ['result' => PlainPunctuation::withoutEmphasis($name)];
	}

	/**
	 * The Source URLs on the page worth opening, each once. A PDF is not: FetchedPages cannot check a
	 * quote from it, and web fetch does not cap its tokens.
	 *
	 * @return list<string>
	 */
	private static function savedUrlsOf(mixed $listed): array
	{
		if (!is_array($listed)) {
			return [];
		}
		$usable = array_filter(
			$listed,
			fn(mixed $url) => is_string($url) && strlen($url) <= self::MAX_URL_LENGTH && WebSearchResults::isHttpUrl($url) && !self::isPdf($url)
		);
		return array_slice(array_values(array_unique($usable)), 0, self::MAX_SAVED_URLS);
	}

	private static function isPdf(string $url): bool
	{
		return preg_match('/\.pdf(?:[?#]|$)/i', $url) === 1;
	}

	/**
	 * The facts the page got from /generate/facts and sends back, without anything malformed.
	 *
	 * @return list<array{claim: string, quote: string, url: string}>
	 */
	private static function factsOf(mixed $listed): array
	{
		if (!is_array($listed)) {
			return [];
		}
		$facts = [];
		foreach (array_slice($listed, 0, self::MAX_FACTS) as $fact) {
			$claim = $fact['claim'] ?? null;
			$quote = $fact['quote'] ?? null;
			$url = $fact['url'] ?? null;
			if (!is_string($claim) || !is_string($quote) || !is_string($url) || !WebSearchResults::isHttpUrl($url)) {
				continue;
			}
			$facts[] = [
				'claim' => mb_substr($claim, 0, self::MAX_FACT_LENGTH),
				'quote' => mb_substr($quote, 0, self::MAX_FACT_LENGTH),
				'url' => $url,
			];
		}
		return $facts;
	}

	/**
	 * The holiday's country as the prompts name it, or "international" in the prompt's language.
	 */
	private function countryLabel(mixed $countryCode, bool $isPolish): string
	{
		if (is_string($countryCode) && $countryCode !== '' && $countryCode !== 'null') {
			$country = $this->entityManager->getRepository(Country::class)->find($countryCode);
			if ($country !== null) {
				return $country->englishName;
			}
		}
		if ($isPolish) {
			return 'międzynarodowy';
		}
		return 'international';
	}

	/**
	 * The Polish name a translation is made from and, for a translated name, the Polish description. A
	 * foreign name alone is ambiguous ("Radio Day", "Special Forces Day"); the Polish text says which
	 * one is meant. It may itself be wrong, so the prompt offers it as identification only.
	 *
	 * @param array<string, mixed> $data the request body
	 */
	private function sourceContext(array $data): string
	{
		$context = '';
		$name = $data['source_name'] ?? null;
		if (is_string($name) && trim($name) !== '') {
			$context .= sprintf("\nIts Polish name is \"%s\".", trim($name));
		}
		$description = $data['source_description'] ?? null;
		if (is_string($description) && trim($description) !== '') {
			$context .= sprintf(
				"\nThe Polish description below only identifies which holiday is meant. It may contain mistakes: do not take facts from it unchecked and do not translate it.\n<polish_description>\n%s\n</polish_description>",
				mb_substr(trim($description), 0, self::MAX_SOURCE_DESCRIPTION_LENGTH)
			);
		}
		return $context;
	}

	/**
	 * The holiday's date as the prompts put it. A fixed holiday has its day and month. A floating one
	 * has no date of its own - the page sends its rule, which goes to the model both as written (the
	 * algorithm's label and arguments, read as they are) and as the date it gives this year, so the
	 * model can compare either with what its search finds: sources describe such holidays by rule
	 * ("last Saturday of March") as often as by a day.
	 *
	 * @param array<string, mixed> $data the request body
	 * @return string|null null when the request carries neither a valid date nor a known rule
	 */
	private function describeDate(array $data, bool $polish): ?string
	{
		$day = filter_var($data['day'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 31]]);
		$month = filter_var($data['month'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]);
		if ($day !== false && $month !== false) {
			if ($polish) {
				return sprintf('%d.%02d (dzień.miesiąc)', $day, $month);
			}
			return sprintf('on %d.%02d (day.month)', $day, $month);
		}

		$algorithm = Algorithm::tryFrom((string)($data['algorithm'] ?? ''));
		$args = $data['algorithm_args'] ?? null;
		if ($algorithm === null || !is_array($args)) {
			return null;
		}
		$rule = sprintf('%s %s', $algorithm->label(), json_encode($args, JSON_UNESCAPED_UNICODE));
		$year = (int)date('Y');
		try {
			$resolved = $this->algorithmResolver->resolve($algorithm, $args, $year);
		} catch (Throwable) {
			// Arguments the admin is still typing can miss a key the resolver needs; the rule alone
			// still tells the model when the holiday falls.
			$resolved = null;
		}

		if ($resolved === null) {
			if ($polish) {
				return sprintf('według reguły: %s (w %d roku reguła nie daje daty)', $rule, $year);
			}
			return sprintf('by the rule: %s (it gives no date in %d)', $rule, $year);
		}
		if ($polish) {
			return sprintf('według reguły: %s - w %d roku %d.%02d (dzień.miesiąc)', $rule, $year, $resolved['day'], $resolved['month']);
		}
		return sprintf('by the rule: %s - in %d on %d.%02d (day.month)', $rule, $year, $resolved['day'], $resolved['month']);
	}
}
