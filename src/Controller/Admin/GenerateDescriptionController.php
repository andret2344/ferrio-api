<?php

namespace App\Controller\Admin;

use App\Entity\Country;
use App\Enum\Algorithm;
use App\Http\JsonBody;
use App\Service\AlgorithmResolver;
use App\Service\AnthropicTimeLimit;
use App\Service\AnthropicUsageLog;
use App\Service\GeneratedTextGuard;
use App\Service\PlainPunctuation;
use App\Service\WebSearchResults;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[Route('/admin/api')]
class GenerateDescriptionController extends AbstractController
{
	/**
	 * Server-side web search, run by Anthropic inside the same request: Claude looks the holiday up
	 * before writing, instead of relying on what it remembers. The cap bounds what one generation
	 * costs - every search is billed and its results are fed back as input tokens.
	 */
	private const array WEB_SEARCH_TOOL = ['type' => 'web_search_20260209', 'name' => 'web_search', 'max_uses' => 3];

	/**
	 * How many times a turn the server loop paused (`pause_turn`) is resumed before giving up.
	 */
	private const int MAX_CONTINUATIONS = 3;

	/**
	 * A non-streaming request sends nothing until the model is done, and the searches make that
	 * take well past the client's default idle timeout of 60 seconds.
	 */
	private const int TIMEOUT_SECONDS = 180;

	/**
	 * How many search results a description offers as its source: the model's pick and a few
	 * alternatives - two searches return about twenty, mostly noise.
	 */
	private const int MAX_SOURCES = 4;

	/** The date note is one sentence by the prompt; this only bounds a model that ignores it. */
	private const int MAX_DATE_NOTE_LENGTH = 500;

	/** Bounds what a pasted Polish description adds to the prompt; a generated one is far shorter. */
	private const int MAX_SOURCE_DESCRIPTION_LENGTH = 4000;

	private readonly string $promptDir;

	public function __construct(
		private readonly HttpClientInterface    $httpClient,
		private readonly EntityManagerInterface $entityManager,
		private readonly AlgorithmResolver      $algorithmResolver,
		private readonly AnthropicUsageLog      $usageLog,
		private readonly LoggerInterface        $logger,
		private readonly string                 $anthropicApiKey,
		?string                                 $promptDir = null,
	)
	{
		$this->promptDir = $promptDir ?? dirname(__DIR__, 3) . '/config/prompts';
	}

	#[Route('/generate', name: 'admin_generate', methods: ['POST'])]
	public function __invoke(Request $request): JsonResponse
	{
		$data = JsonBody::of($request) ?? [];
		$type = $data['type'] ?? 'description_pl';
		$name = $data['name'] ?? null;
		$isPolish = !in_array($type, ['name', 'description'], true);

		$date = $this->describeDate($data, $isPolish);
		if ($date === null || !$name) {
			return $this->json(['error' => 'A name and a date (day and month, or a floating rule) are required.'], 400);
		}

		if ($this->anthropicApiKey === '') {
			return $this->json(['error' => 'Anthropic API key is not configured.'], 500);
		}

		$defaultLanguage = 'English';
		if ($isPolish) {
			$defaultLanguage = 'polski';
		}
		$vars = [
			'{name}' => $name,
			'{date}' => $date,
			'{language}' => $data['language'] ?? $defaultLanguage,
			'{country}' => $this->countryLabel($data['country'] ?? null, $isPolish),
			'{source}' => $this->sourceContext($data),
		];
		[$systemPrompt, $userPrompt, $maxTokens] = $this->prompts($type, $vars);

		// Sessions are files locked while open, so a session left open through the minutes Anthropic
		// takes would stall every other request of the admin's browser. Nothing below reads it; the
		// firewall reopens it briefly to store the token when the response goes out.
		$request->getSession()->save();

		$answer = $this->ask($type, $systemPrompt, $userPrompt, $maxTokens);
		if (isset($answer['error'])) {
			return $this->json(['error' => $answer['error']], 502);
		}
		return $this->result($type, $answer['content'], $answer['search_results']);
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
	 * The Polish name and description a translation is made from. A foreign name alone is ambiguous
	 * ("Radio Day", "Special Forces Day") and once gave descriptions of other holidays; the Polish text
	 * says which one is meant. It may itself be wrong, so the prompt offers it as identification only.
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
	 * @param array<string, string> $vars
	 * @return array{string, string, int} the system prompt, the user prompt and the token cap
	 */
	private function prompts(string $type, array $vars): array
	{
		return match ($type) {
			'name' => [$this->loadPrompt('name_system', $vars), $this->loadPrompt('name_user', $vars), 2048],
			'description' => [$this->loadPrompt('description_system', $vars), $this->loadPrompt('description_user', $vars), 4096],
			default => [$this->loadPrompt('description_system_pl', $vars), $this->loadPrompt('description_user_pl', $vars), 4096],
		};
	}

	/**
	 * Asks the model, resuming a turn the server paused (`pause_turn`) a few times at most.
	 *
	 * @return array{content: list<array<string, mixed>>, search_results: array<string, mixed>}|array{error: string}
	 */
	private function ask(string $type, string $systemPrompt, string $userPrompt, int $maxTokens): array
	{
		$messages = [['role' => 'user', 'content' => $userPrompt]];
		$searchResults = [];
		for ($continuation = 0; ; $continuation++) {
			$result = $this->send($systemPrompt, $messages, $maxTokens);
			if (is_string($result)) {
				return ['error' => $result];
			}
			$this->usageLog->record($type, $result);
			// Collected from every response, as a resumed turn may not repeat the searches it paused after.
			$searchResults += WebSearchResults::collect($result['content'] ?? []);

			$stopReason = $result['stop_reason'] ?? null;
			$stopError = self::stopError($stopReason);
			if ($stopError !== null) {
				return ['error' => $stopError];
			}
			if ($stopReason !== 'pause_turn' || $continuation >= self::MAX_CONTINUATIONS) {
				return ['content' => $result['content'] ?? [], 'search_results' => $searchResults];
			}
			// The paused turn goes back as-is and the server resumes it; the list is rebuilt rather than
			// appended to, so the roles keep alternating.
			$messages = [
				['role' => 'user', 'content' => $userPrompt],
				['role' => 'assistant', 'content' => $result['content']],
			];
		}
	}

	/**
	 * One request to Anthropic. A connection that fails, times out or brings something other than JSON
	 * is logged and told to the admin, instead of ending as a bare 500.
	 *
	 * @param list<array<string, mixed>> $messages
	 * @return array<string, mixed>|string the decoded answer, or what went wrong as a sentence for the admin
	 */
	private function send(string $systemPrompt, array $messages, int $maxTokens): array|string
	{
		AnthropicTimeLimit::allow(self::TIMEOUT_SECONDS);
		try {
			$response = $this->httpClient->request('POST', 'https://api.anthropic.com/v1/messages', [
				'headers' => [
					'x-api-key' => $this->anthropicApiKey,
					'anthropic-version' => '2023-06-01',
					'content-type' => 'application/json',
				],
				'json' => [
					'model' => 'claude-sonnet-4-6',
					'max_tokens' => $maxTokens,
					// The marker also makes the API cache search results between the steps of this very
					// request, so a second search does not pay for the first one's results again.
					'system' => [['type' => 'text', 'text' => $systemPrompt, 'cache_control' => ['type' => 'ephemeral']]],
					'messages' => $messages,
					'tools' => [self::WEB_SEARCH_TOOL],
				],
				'timeout' => self::TIMEOUT_SECONDS,
			]);
			$result = $response->toArray(false);
			$status = $response->getStatusCode();
		} catch (TimeoutExceptionInterface $exception) {
			$this->logger->error('Anthropic did not answer in time.', ['exception' => $exception]);
			return 'Anthropic did not answer in time. Try again.';
		} catch (ExceptionInterface $exception) {
			$this->logger->error('The request to Anthropic failed.', ['exception' => $exception]);
			return 'The connection to Anthropic failed. Try again.';
		}

		if ($status !== 200) {
			return $result['error']['message'] ?? 'Unknown API error';
		}
		return $result;
	}

	/** Why an answer that ended this way is no text to use, or null when it is complete or only paused. */
	private static function stopError(?string $stopReason): ?string
	{
		return match ($stopReason) {
			'max_tokens' => 'The model ran out of room and its text is cut off. Try again.',
			'refusal' => 'The model refused to write this text.',
			default => null,
		};
	}

	/**
	 * The text of the model's last run, with the source and date note it gave for a description.
	 *
	 * @param list<array<string, mixed>> $content
	 * @param array<string, mixed> $searchResults
	 */
	private function result(string $type, array $content, array $searchResults): JsonResponse
	{
		$text = trim(implode('', array_map(fn(array $block) => (string)($block['text'] ?? ''), self::finalRun($content))));

		// A translated name has nowhere to keep a source; the link belongs to the description. Only the
		// Polish description checks the date: it is one per holiday, so one check is enough.
		$sources = [];
		$dateNote = null;
		if ($type === 'name') {
			$text = self::taggedResult($text);
		} else {
			[$text, $lines] = self::splitControlLines($text);
			// The model may also put these lines inside the tags.
			[$text, $innerLines] = self::splitControlLines(self::taggedResult($text));
			$lines += $innerLines;
			$sources = self::sources($searchResults, self::urlOrNull($lines['SOURCE'] ?? null));
			$dateNote = self::dateNote($lines['DATE'] ?? null);
		}
		$text = PlainPunctuation::apply($text);
		if ($text === '') {
			return $this->json(['error' => 'The model returned no text.'], 502);
		}
		$problem = GeneratedTextGuard::problem($text);
		if ($problem === null && $type === 'name' && str_contains($text, "\n")) {
			$problem = 'The model returned more than a name. Try again.';
		}
		if ($problem !== null) {
			return $this->json(['error' => $problem], 502);
		}

		return $this->json(['result' => $text, 'sources' => $sources, 'date_note' => $dateNote]);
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

	/**
	 * The answer is the run of text blocks after the last search. Text before a search is the model
	 * announcing what it is about to look up, and the answer itself arrives split into several
	 * blocks wherever a citation starts or ends, so the caller joins the run back together.
	 *
	 * @param list<array<string, mixed>> $content
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function finalRun(array $content): array
	{
		$run = [];
		foreach ($content as $block) {
			if (($block['type'] ?? null) !== 'text') {
				$run = [];
				continue;
			}
			$run[] = $block;
		}
		return $run;
	}

	/**
	 * What the model put between the `<result>` tags the prompts ask for. It likes to open with a remark
	 * about its work ("I have enough information..."); outside the tags that is dropped instead of
	 * costing the whole paid answer. The last pair wins, as earlier ones are drafts, and a missing closing
	 * tag is forgiven. Without tags the answer stays whole, for GeneratedTextGuard to judge.
	 */
	private static function taggedResult(string $text): string
	{
		$start = strrpos($text, '<result>');
		if ($start === false) {
			return $text;
		}
		return trim(explode('</result>', substr($text, $start + strlen('<result>')), 2)[0]);
	}

	/**
	 * Cuts off the control lines the description prompts ask for at the end of the answer, in any
	 * order - `SOURCE: <url | none>` and, in the Polish prompt, `DATE: <ok | note>` - so they never
	 * land in a description, whatever they hold.
	 *
	 * @return array{string, array<string, string>} the text without them, and their values by keyword
	 */
	private static function splitControlLines(string $text): array
	{
		$lines = [];
		while (preg_match('/(?:^|\n)[ \t]*(SOURCE|DATE):[ \t]*([^\n]*?)[ \t]*$/u', $text, $match, PREG_OFFSET_CAPTURE) === 1) {
			$lines[$match[1][0]] ??= $match[2][0];
			$text = rtrim(substr($text, 0, $match[0][1]));
		}
		return [$text, $lines];
	}

	private static function urlOrNull(?string $value): ?string
	{
		if ($value === null || !WebSearchResults::isHttpUrl($value)) {
			return null;
		}
		return $value;
	}

	/**
	 * What the model found about the date, for the admin to read - null when it says the date
	 * agrees with the sources, or says nothing. Never applied to the holiday: holiday blogs
	 * disagree, and the date stays the admin's decision.
	 */
	private static function dateNote(?string $value): ?string
	{
		if ($value === null) {
			return null;
		}
		$value = trim($value);
		if ($value === '' || strcasecmp($value, 'ok') === 0) {
			return null;
		}
		return mb_substr($value, 0, self::MAX_DATE_NOTE_LENGTH);
	}

	/**
	 * What the page offers as the description's source, for the admin to open and pick: the page
	 * the model says it relied on, only when the search really returned it, then other results in
	 * search order. A page the model names is no proof the text rests on it - hence a choice, not
	 * a value written into the field.
	 *
	 * @param array<string, string> $searchResults URL => title, see WebSearchResults::collect()
	 * @return list<array{url: string, title: string, recommended: bool}>
	 */
	private static function sources(array $searchResults, ?string $namedUrl): array
	{
		$recommended = null;
		if ($namedUrl !== null) {
			$recommended = WebSearchResults::find($searchResults, $namedUrl);
		}

		$sources = [];
		if ($recommended !== null) {
			$sources[] = ['url' => $recommended, 'title' => $searchResults[$recommended], 'recommended' => true];
		}
		foreach ($searchResults as $url => $title) {
			if (count($sources) >= self::MAX_SOURCES) {
				break;
			}
			if ($url !== $recommended) {
				$sources[] = ['url' => $url, 'title' => $title, 'recommended' => false];
			}
		}
		return $sources;
	}

	/** @param array<string, string|int> $vars */
	private function loadPrompt(string $name, array $vars): string
	{
		$path = $this->promptDir . '/' . $name . '.txt';
		$template = file_get_contents($path);

		if ($template === false) {
			throw new RuntimeException(sprintf('Prompt template not found: %s', $path));
		}

		// "{file:description_style_pl}" pulls in a shared prompt file: the style rules are also served to
		// agents (GET /agent/vocabulary), which must not get the generator's DATE/SOURCE output contract.
		$template = (string)preg_replace_callback(
			'/\{file:([a-z_]+)\}/',
			fn(array $match) => rtrim($this->loadPrompt($match[1], [])),
			$template
		);

		return strtr($template, $vars);
	}
}
