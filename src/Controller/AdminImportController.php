<?php

namespace App\Controller;

use App\DTO\HolidayCandidate;
use App\DTO\ImportTile;
use App\Entity\AdminUser;
use App\Entity\Category;
use App\Entity\Country;
use App\Entity\HolidayBlacklistEntry;
use App\Entity\HolidayImportCandidate;
use App\Entity\HolidayImportDescription;
use App\Entity\HolidayImportSubmission;
use App\Entity\Language;
use App\Enum\BlacklistReason;
use App\Enum\ImportCandidateStatus;
use App\Service\Import\HolidayImportService;
use App\Service\Import\HolidayVerifier;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The holiday import page: paste a list from a blog, get persistent tiles for what is not stored yet,
 * and settle each one - verify it on the web, add it, reject it onto the blacklist, or drop the tile.
 *
 * Every tile action answers with the tile re-rendered (`html`), or `html: null` when the tile is gone,
 * so the page swaps it in place and the server stays the only place that decides how a tile looks.
 */
#[Route('/admin', name: 'admin_import')]
class AdminImportController extends AbstractController
{
	public const string CSRF_TOKEN_ID = 'holiday_import';

	/** Generous for a pasted blog page, small enough that a mistaken paste of a whole book is refused. */
	private const int MAX_TEXT_LENGTH = 200_000;

	private const string RESULT_FLASH = 'import_result';

	public function __construct(
		private readonly HolidayImportService   $importService,
		private readonly EntityManagerInterface $entityManager,
	)
	{
	}

	#[Route('/import', name: '', methods: ['GET'])]
	public function index(Request $request): Response
	{
		$result = null;
		$flashes = $request->getSession()->getFlashBag()->get(self::RESULT_FLASH);
		if ($flashes !== []) {
			$result = $flashes[0];
		}

		$tiles = $this->tileViews($this->importService->tiles());
		$agents = [];
		$countries = [];
		foreach ($tiles as $tile) {
			foreach ($tile['contributors'] as $contributor) {
				if ($contributor['kind'] === 'agent') {
					$agents[$contributor['name']] = true;
				}
			}
			foreach ($tile['countries'] as $country) {
				$countries[$country['code']] = $country['name'];
			}
		}
		ksort($agents);
		asort($countries);

		return $this->render('admin/import/index.html.twig', [
			'tiles' => $tiles,
			'result' => $result,
			'reasons' => BlacklistReason::cases(),
			'agentNames' => array_keys($agents),
			'countryNames' => $countries,
		]);
	}

	#[Route('/import', name: '_paste', methods: ['POST'])]
	public function paste(Request $request): RedirectResponse
	{
		if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, (string)$request->request->get('_token', ''))) {
			$this->addFlash('error', 'The form expired - paste the text again.');
			return $this->redirectToRoute('admin_import');
		}
		$text = (string)$request->request->get('text', '');
		if (trim($text) === '') {
			$this->addFlash('error', 'Paste some text first.');
			return $this->redirectToRoute('admin_import');
		}
		if (mb_strlen($text) > self::MAX_TEXT_LENGTH) {
			$this->addFlash('error', sprintf('The text is too long - paste at most %d characters at once.', self::MAX_TEXT_LENGTH));
			return $this->redirectToRoute('admin_import');
		}

		$pastedBy = $this->getUser();
		if (!$pastedBy instanceof AdminUser) {
			$pastedBy = null;
		}
		$this->addFlash(self::RESULT_FLASH, $this->importService->import($text, $pastedBy)->toArray());
		return $this->redirectToRoute('admin_import');
	}

	#[Route('/import/blacklist', name: '_blacklist', methods: ['GET'])]
	public function blacklist(): Response
	{
		$entries = $this->entityManager->getRepository(HolidayBlacklistEntry::class)
			->findBy([], ['createdAt' => 'DESC', 'id' => 'DESC']);
		return $this->render('admin/import/blacklist.html.twig', ['entries' => $entries]);
	}

	/**
	 * The tile as it stands now. The page asks for it when the admin comes back from the "Add" tab,
	 * so a tile whose holiday was just stored disappears without a reload.
	 */
	#[Route('/api/import/{id<\d+>}', name: '_show', methods: ['GET'])]
	public function show(int $id): JsonResponse
	{
		$candidate = $this->candidate($id);
		if ($candidate === null) {
			return $this->json(['html' => null, 'row' => null]);
		}
		return $this->json($this->rendered($candidate));
	}

	#[Route('/api/import/{id<\d+>}/remove', name: '_remove', methods: ['POST'])]
	public function remove(int $id, Request $request): JsonResponse
	{
		$data = $this->payload($request);
		if ($data === null) {
			return $this->json(['error' => 'Invalid CSRF token.'], 403);
		}
		$candidate = $this->candidate($id);
		if ($candidate === null) {
			return $this->json(['error' => 'Tile not found.'], 404);
		}
		$this->importService->remove($candidate);
		return $this->json(['html' => null, 'row' => null]);
	}

	#[Route('/api/import/{id<\d+>}/reject', name: '_reject', methods: ['POST'])]
	public function reject(int $id, Request $request): JsonResponse
	{
		$data = $this->payload($request);
		if ($data === null) {
			return $this->json(['error' => 'Invalid CSRF token.'], 403);
		}
		$candidate = $this->candidate($id);
		if ($candidate === null) {
			return $this->json(['error' => 'Tile not found.'], 404);
		}
		$reason = BlacklistReason::tryFrom((string)($data['reason'] ?? ''));
		if ($reason === null) {
			return $this->json(['error' => 'Pick a reason.'], 400);
		}
		try {
			$this->importService->reject($candidate, $reason, (string)($data['comment'] ?? ''));
		} catch (InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], 400);
		}
		return $this->json(['html' => null, 'row' => null]);
	}

	#[Route('/api/import/{id<\d+>}/ignore', name: '_ignore', methods: ['POST'])]
	public function ignore(int $id, Request $request): JsonResponse
	{
		$data = $this->payload($request);
		if ($data === null) {
			return $this->json(['error' => 'Invalid CSRF token.'], 403);
		}
		$candidate = $this->candidate($id);
		if ($candidate === null) {
			return $this->json(['error' => 'Tile not found.'], 404);
		}
		try {
			$this->importService->ignoreConflicts($candidate);
		} catch (InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], 400);
		}
		return $this->json($this->rendered($candidate));
	}

	#[Route('/api/import/{id<\d+>}/distinct', name: '_distinct', methods: ['POST'])]
	public function distinct(int $id, Request $request): JsonResponse
	{
		$data = $this->payload($request);
		if ($data === null) {
			return $this->json(['error' => 'Invalid CSRF token.'], 403);
		}
		$candidate = $this->candidate($id);
		if ($candidate === null) {
			return $this->json(['error' => 'Tile not found.'], 404);
		}
		try {
			$this->importService->markDistinct($candidate);
		} catch (InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], 400);
		}
		return $this->json($this->rendered($candidate));
	}

	#[Route('/api/import/{id<\d+>}/link', name: '_link', methods: ['POST'])]
	public function link(int $id, Request $request): JsonResponse
	{
		$data = $this->payload($request);
		if ($data === null) {
			return $this->json(['error' => 'Invalid CSRF token.'], 403);
		}
		$candidate = $this->candidate($id);
		if ($candidate === null) {
			return $this->json(['error' => 'Tile not found.'], 404);
		}
		$kind = (string)($data['kind'] ?? '');
		$metadataId = filter_var($data['metadata_id'] ?? null, FILTER_VALIDATE_INT);
		if (!in_array($kind, ['fixed', 'floating'], true) || $metadataId === false) {
			return $this->json(['error' => 'Pick a stored holiday.'], 400);
		}
		try {
			$this->importService->link($candidate, $kind, $metadataId);
		} catch (InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], 400);
		}
		return $this->json($this->rendered($candidate));
	}

	/**
	 * The verifier is an action argument rather than a constructor dependency: it is the one action
	 * that talks to the Anthropic API, and the rest of the page should not build an HTTP client.
	 */
	#[Route('/api/import/{id<\d+>}/verify', name: '_verify', methods: ['POST'])]
	public function verify(int $id, Request $request, HolidayVerifier $verifier): JsonResponse
	{
		$data = $this->payload($request);
		if ($data === null) {
			return $this->json(['error' => 'Invalid CSRF token.'], 403);
		}
		$candidate = $this->candidate($id);
		if ($candidate === null) {
			return $this->json(['error' => 'Tile not found.'], 404);
		}
		// Sessions are files locked while open: a batch of checks would otherwise run one at a time
		// and stall the rest of the panel. Released only after the CSRF check, which reads it.
		$request->getSession()->save();
		try {
			$verification = $verifier->verify($candidate->name, $candidate->sortedDates());
		} catch (RuntimeException $exception) {
			return $this->json(['error' => $exception->getMessage()], 502);
		}
		$candidate->verify($verification, new DateTimeImmutable());
		$this->entityManager->flush();
		return $this->json($this->rendered($candidate));
	}

	#[Route('/api/import/blacklist/{id<\d+>}/restore', name: '_restore', methods: ['POST'])]
	public function restore(int $id, Request $request): JsonResponse
	{
		$data = $this->payload($request);
		if ($data === null) {
			return $this->json(['error' => 'Invalid CSRF token.'], 403);
		}
		$entry = $this->entityManager->getRepository(HolidayBlacklistEntry::class)->find($id);
		if ($entry === null) {
			return $this->json(['error' => 'Entry not found.'], 404);
		}
		$this->importService->restore($entry);
		return $this->json(['ok' => true]);
	}

	/**
	 * @return array<string, mixed>|null the decoded body, or null when its CSRF token is invalid
	 */
	private function payload(Request $request): ?array
	{
		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			$data = [];
		}
		if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, (string)($data['_token'] ?? ''))) {
			return null;
		}
		return $data;
	}

	private function candidate(int $id): ?HolidayImportCandidate
	{
		return $this->entityManager->getRepository(HolidayImportCandidate::class)->find($id);
	}

	/**
	 * @return array{html: string|null, row: string|null} the tile's detail and its list row, both null
	 *         once it needs no decision
	 */
	private function rendered(HolidayImportCandidate $candidate): array
	{
		$tile = $this->importService->tile($candidate);
		if ($tile->status === ImportCandidateStatus::RESOLVED) {
			return ['html' => null, 'row' => null];
		}
		$view = $this->tileViews([$tile])[0];
		return [
			'html' => $this->renderView('admin/import/_tile.html.twig', ['tile' => $view]),
			'row' => $this->renderView('admin/import/_row.html.twig', ['tile' => $view]),
		];
	}

	/**
	 * Everything the row and detail templates need, worked out here so the page and the JSON actions
	 * render a tile identically.
	 *
	 * @param list<ImportTile> $tiles
	 *
	 * @return list<array<string, mixed>>
	 */
	private function tileViews(array $tiles): array
	{
		$keys = [];
		foreach ($tiles as $tile) {
			foreach ($tile->candidate->distinctFrom ?? [] as $key) {
				$keys[] = $key;
			}
			foreach ($tile->submissions as $submission) {
				if ($submission->conflictWith !== null) {
					$keys[] = $submission->conflictWith;
				}
			}
		}
		$keyNames = $this->importService->keyNames(array_values(array_unique($keys)));
		$stored = $this->importService->evaluator()->only(array_values(array_unique($keys)));
		$countryNames = [];
		foreach ($this->entityManager->getRepository(Country::class)->findAll() as $country) {
			$countryNames[$country->isoCode] = $country->englishName;
		}
		$tagNames = [];
		foreach ($this->entityManager->getRepository(Category::class)->findAll() as $tag) {
			$tagNames[$tag->slug] = $tag->nameFor(Language::DEFAULT_CODE) ?? $tag->slug;
		}
		return array_map(fn(ImportTile $tile) => self::tileView($tile, $keyNames, $stored, $countryNames, $tagNames), $tiles);
	}

	/**
	 * @param array<string, string> $keyNames
	 * @param array<string, HolidayCandidate> $stored
	 * @param array<string, string> $countryNames
	 * @param array<string, string> $tagNames
	 *
	 * @return array<string, mixed>
	 */
	private static function tileView(ImportTile $tile, array $keyNames, array $stored, array $countryNames, array $tagNames): array
	{
		$candidate = $tile->candidate;
		$primary = $candidate->primaryDate();

		$countries = [];
		$tags = [];
		$notes = [];
		$conflicts = [];
		foreach ($tile->submissions as $submission) {
			$by = self::submitter($submission);
			if ($submission->countryCode !== null) {
				$code = $submission->countryCode;
				$countries[$code] ??= ['code' => $code, 'name' => $countryNames[$code] ?? $code, 'count' => 0];
				$countries[$code]['count']++;
			}
			foreach ($submission->tags ?? [] as $slug) {
				$tags[$slug] ??= ['slug' => $slug, 'name' => $tagNames[$slug] ?? $slug, 'count' => 0, 'missing' => !isset($tagNames[$slug])];
				$tags[$slug]['count']++;
			}
			if ($submission->note !== null) {
				$notes[] = ['by' => $by, 'text' => $submission->note];
			}
			if ($submission->conflictResolution !== null) {
				$conflicts[] = [
					'by' => $by,
					'resolution' => $submission->conflictResolution,
					'reason' => $submission->conflictReason,
					'key' => (string)$submission->conflictWith,
					'with' => $keyNames[(string)$submission->conflictWith] ?? 'a holiday deleted since',
					'withTile' => str_starts_with((string)$submission->conflictWith, 'tile:'),
				];
			}
		}
		usort($countries, fn(array $left, array $right) => $right['count'] <=> $left['count']);
		usort($tags, fn(array $left, array $right) => $right['count'] <=> $left['count']);

		$sameName = self::sameNameElsewhere($tile, array_column($countries, 'code'), $conflicts, $stored, $countryNames);
		$alternatives = array_map(fn(array $alternative) => self::storedView($alternative['candidate'], $countryNames) + [
				'score' => $alternative['score'],
				'sameDate' => $primary !== null && $alternative['candidate']->day === $primary['day'] && $alternative['candidate']->month === $primary['month'],
			], $tile->alternatives);

		$versions = array_map(fn(HolidayImportDescription $description) => [
			'version' => $description->version,
			'by' => $description->agent?->name,
			'merge' => $description->isMerge(),
			'at' => $description->createdAt,
		], $tile->descriptions);

		$contributors = self::contributors($tile);
		$fromAgent = false;
		foreach ($contributors as $contributor) {
			if ($contributor['kind'] === 'agent') {
				$fromAgent = true;
			}
		}

		return [
			'id' => $candidate->id,
			'name' => $candidate->name,
			'status' => $tile->status,
			'dates' => $candidate->sortedDates(),
			'month' => $primary['month'] ?? null,
			'conflictingDates' => $tile->conflictingDates,
			'match' => $tile->match === null ? null : self::storedView($tile->match, $countryNames),
			'alternatives' => $alternatives,
			'elsewhere' => $sameName['elsewhere'],
			'verification' => $candidate->verification,
			'verifiedAt' => $candidate->verifiedAt,
			'contributors' => $contributors,
			'fromAgent' => $fromAgent,
			'submittedSources' => self::submittedSources($tile),
			'countries' => array_values($countries),
			'tags' => array_values($tags),
			'notes' => $notes,
			'conflicts' => $conflicts,
			'otherConflicts' => $sameName['otherConflicts'],
			'distinctFrom' => $sameName['distinctFrom'],
			'description' => $tile->currentDescription(),
			'descriptionVersions' => $versions,
		];
	}

	/**
	 * The stored holidays of the tile's name it is kept apart from, each listed once. Those of another
	 * country - found by the evaluator or declared distinct by an agent - form one list, each carrying the
	 * agents' answers about it; the rest of `distinct_from` (the admin's "Different holiday" on a date
	 * conflict, holidays deleted since) is listed apart. Answers about no listed holiday (another
	 * proposal, a holiday linked or deleted since) are returned on their own.
	 *
	 * @param list<string> $countries the countries the tile's submissions gave
	 * @param list<array<string, mixed>> $conflicts
	 * @param array<string, HolidayCandidate> $stored
	 * @param array<string, string> $countryNames
	 *
	 * @return array{elsewhere: list<array<string, mixed>>, distinctFrom: list<array<string, mixed>>, otherConflicts: list<array<string, mixed>>}
	 */
	private static function sameNameElsewhere(ImportTile $tile, array $countries, array $conflicts, array $stored, array $countryNames): array
	{
		$answered = [];
		foreach ($conflicts as $conflict) {
			$answered[$conflict['key']] = true;
		}
		$elsewhere = [];
		foreach ($tile->elsewhere as $holiday) {
			$elsewhere[$holiday->key()] = $holiday;
		}
		$distinctFrom = [];
		foreach ($tile->candidate->distinctFrom ?? [] as $key) {
			$holiday = $stored[$key] ?? null;
			if ($holiday !== null && (isset($answered[$key]) || self::isOfOtherCountry($holiday, $countries))) {
				$elsewhere[$key] = $holiday;
			} elseif ($holiday !== null) {
				$distinctFrom[] = self::storedView($holiday, $countryNames);
			} else {
				[$kind, $metadataId] = explode(':', $key, 2);
				$distinctFrom[] = ['kind' => $kind, 'id' => (int)$metadataId, 'name' => 'a holiday deleted since', 'day' => null, 'month' => null, 'country' => null];
			}
		}
		usort($elsewhere, fn(HolidayCandidate $left, HolidayCandidate $right) => [$left->month, $left->day] <=> [$right->month, $right->day]);

		$listed = [];
		foreach ($elsewhere as $holiday) {
			$listed[] = self::storedView($holiday, $countryNames) + [
					'verdicts' => array_filter($conflicts, fn(array $conflict) => $conflict['key'] === $holiday->key()) |> array_values(...),
				];
		}
		$listedKeys = array_map(fn(HolidayCandidate $holiday) => $holiday->key(), $elsewhere);
		return [
			'elsewhere' => $listed,
			'distinctFrom' => $distinctFrom,
			'otherConflicts' => array_filter($conflicts, fn(array $conflict) => !in_array($conflict['key'], $listedKeys, true)) |> array_values(...),
		];
	}

	/**
	 * @param list<string> $countries
	 */
	private static function isOfOtherCountry(HolidayCandidate $holiday, array $countries): bool
	{
		return $countries !== [] && $holiday->countryCode !== null && !in_array($holiday->countryCode, $countries, true);
	}

	/**
	 * A stored holiday as the tile shows it: name, link target, date and country.
	 *
	 * @param array<string, string> $countryNames
	 *
	 * @return array{kind: string, id: int, name: string, day: ?int, month: ?int, country: array{code: string, name: string}|null}
	 */
	private static function storedView(HolidayCandidate $holiday, array $countryNames): array
	{
		$country = null;
		if ($holiday->countryCode !== null) {
			$country = ['code' => $holiday->countryCode, 'name' => $countryNames[$holiday->countryCode] ?? $holiday->countryCode];
		}
		return [
			'kind' => $holiday->kind,
			'id' => $holiday->metadataId,
			'name' => $holiday->name,
			'day' => $holiday->day,
			'month' => $holiday->month,
			'country' => $country,
		];
	}

	private static function submitter(HolidayImportSubmission $submission): string
	{
		if ($submission->agent !== null) {
			return $submission->agent->name;
		}
		if ($submission->admin !== null) {
			return $submission->admin->username;
		}
		return '';
	}

	/**
	 * Who handed the import this holiday, each once, in the order they first did: agents by their
	 * account name, admins by username (a paste). Tiles from before submissions were recorded have none.
	 *
	 * @return list<array{name: string, kind: string, count: int}>
	 */
	private static function contributors(ImportTile $tile): array
	{
		$contributors = [];
		foreach ($tile->submissions as $submission) {
			if ($submission->agent !== null) {
				$key = 'agent:' . $submission->agent->name;
				$entry = ['name' => $submission->agent->name, 'kind' => 'agent', 'count' => 0];
			} else {
				if ($submission->admin !== null) {
					$key = 'admin:' . $submission->admin->username;
					$entry = ['name' => $submission->admin->username, 'kind' => 'admin', 'count' => 0];
				} else {
					continue;
				}
			}
			$contributors[$key] ??= $entry;
			$contributors[$key]['count']++;
		}
		return array_values($contributors);
	}

	/**
	 * The pages agents said they found the holiday on, each once, shown as links. "Add" may prefill the
	 * first one, but the form marks it unchecked until the admin opens it: an agent naming a page is no
	 * proof the page says so.
	 *
	 * @return list<array{url: string, by: string}>
	 */
	private static function submittedSources(ImportTile $tile): array
	{
		$sources = [];
		foreach ($tile->submissions as $submission) {
			if ($submission->sourceUrl === null || isset($sources[$submission->sourceUrl])) {
				continue;
			}
			$by = '';
			if ($submission->agent !== null) {
				$by = $submission->agent->name;
			}
			$sources[$submission->sourceUrl] = ['url' => $submission->sourceUrl, 'by' => $by];
		}
		return array_values($sources);
	}
}
