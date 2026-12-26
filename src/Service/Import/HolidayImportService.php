<?php

namespace App\Service\Import;

use App\DTO\AgentProposal;
use App\DTO\HolidayCandidate;
use App\DTO\ImportPrefill;
use App\DTO\ImportTile;
use App\DTO\DatedName;
use App\DTO\SubmissionResult;
use App\Entity\AgentAccount;
use App\Entity\Country;
use App\Entity\HolidayBlacklistEntry;
use App\Entity\HolidayImportCandidate;
use App\Entity\HolidayImportSubmission;
use App\Entity\Language;
use App\Enum\BlacklistReason;
use App\Enum\ConflictResolution;
use App\Enum\HolidayDiffStatus;
use App\Enum\HolidayKind;
use App\Enum\ImportCandidateStatus;
use App\Enum\SubmissionFate;
use App\Enum\SubmissionVerdict;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;

/**
 * The import page's model: turns agents' proposals into persistent tiles, and works out on every
 * render where each tile stands against the holidays stored at that moment.
 *
 * Every "is this the same holiday" question - stored holiday, existing tile, blacklist entry - goes
 * through HolidayNameMatcher at MATCH_THRESHOLD, so "Dzień Kota" and "Światowy Dzień Kotów" are one
 * tile, one blacklist hit and one stored holiday alike. Exact-text comparison anywhere in here would
 * bring back exactly the duplicates the matcher exists to catch.
 *
 * Nothing here stores a holiday: "Add" on a tile leads to the regular create form, and the tile
 * resolves itself once the holiday exists.
 *
 * Tiles come in through agents (`submit`); admin pastes used to be a second way in, and their
 * submissions stay in the history. Each holiday that reaches a tile is recorded as a
 * HolidayImportSubmission, which is what the tile shows as "who added it".
 */
class HolidayImportService
{
	/** How many close stored names an ambiguous tile offers as "this is it". */
	public const int MAX_ALTERNATIVES = 3;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly HolidayDiffService     $diffService,
	)
	{
	}

	/**
	 * One holiday from an agent: lands on a tile of the same name, or a new one. Its date counts once
	 * per agent and tile - agents read the same blogs, so the same agent repeating itself
	 * is not a second source.
	 *
	 * The matcher compares names only, so a name shared by holidays of different countries ("Dzień
	 * Niepodległości") is put to the agent as a conflict whenever both sides name a country and they
	 * differ - against a stored holiday, or against tiles that only carry other countries. The agent
	 * answers by sending the proposal again with `same` or `distinct`; one answer covers the submission.
	 */
	public function submit(AgentAccount $agent, AgentProposal $proposal): SubmissionResult
	{
		$now = new DateTimeImmutable();
		$tokens = HolidayNameMatcher::tokens($proposal->name);
		$matching = $this->matchingTiles($tokens);
		$tileCountries = $this->tileCountries(array_map(fn(HolidayImportCandidate $tile) => $tile->id, $matching));
		['stored' => $stored, 'dateDiffers' => $dateDiffers] = $this->storedFor($proposal, $tokens);

		$route = $this->settleStoredCountry($agent, $proposal, $stored, $matching, $tileCountries, $now);
		if ($route instanceof SubmissionResult) {
			return $route;
		}

		if ($route['stored'] !== null && !$dateDiffers) {
			$this->record($agent, $proposal, SubmissionVerdict::EXISTS, null, $now, $route['conflictWith']);
			return new SubmissionResult(SubmissionVerdict::EXISTS, $route['stored']->name);
		}

		if (self::bestMatch($tokens, $this->blacklistWithTokens()) !== null) {
			$this->record($agent, $proposal, SubmissionVerdict::REJECTED, null, $now, $route['conflictWith']);
			return new SubmissionResult(SubmissionVerdict::REJECTED);
		}

		$tile = $route['preferred'];
		if ($tile === null && $matching !== []) {
			$picked = $this->pickAmongTiles($agent, $proposal, $matching, $tileCountries, $route['conflictWith'], $now);
			if ($picked instanceof SubmissionResult) {
				return $picked;
			}
			['tile' => $tile, 'conflictWith' => $route['conflictWith']] = $picked;
		}

		return $this->land($agent, $proposal, $tile, $route, $now);
	}

	/**
	 * A stored holiday of the name but of another country: the agent is asked whether it is the same
	 * one, unless a tile already declared different from it for this country takes the proposal.
	 *
	 * @param list<HolidayImportCandidate> $matching
	 * @param array<int, array<string, int>> $tileCountries
	 * @return array{stored: ?HolidayCandidate, preferred: ?HolidayImportCandidate, distinctFrom: ?string, linkTo: ?HolidayCandidate, conflictWith: ?string}|SubmissionResult
	 */
	private function settleStoredCountry(
		AgentAccount      $agent,
		AgentProposal     $proposal,
		?HolidayCandidate $stored,
		array             $matching,
		array             $tileCountries,
		DateTimeImmutable $now
	): array|SubmissionResult
	{
		$route = ['stored' => $stored, 'preferred' => null, 'distinctFrom' => null, 'linkTo' => null, 'conflictWith' => null];
		$country = $proposal->details->countryCode;
		if ($stored === null || $country === null || $stored->countryCode === null || $stored->countryCode === $country) {
			return $route;
		}
		// A tile already declared a different holiday from this one, for this country, takes the
		// proposal without asking again - otherwise every agent would be asked the same question.
		foreach ($matching as $tile) {
			if ($tile->isDistinctFrom($stored->key()) && isset($tileCountries[$tile->id][$country])) {
				return [...$route, 'stored' => null, 'preferred' => $tile, 'distinctFrom' => $stored->key()];
			}
		}
		$answer = $proposal->conflictAnswer;
		if ($answer === null) {
			$this->record($agent, $proposal, SubmissionVerdict::CONFLICT, null, $now, $stored->key());
			return new SubmissionResult(SubmissionVerdict::CONFLICT, $stored->name, null, $this->storedConflict($stored));
		}
		$route['conflictWith'] = $stored->key();
		if ($answer->resolution === ConflictResolution::DISTINCT) {
			return [...$route, 'stored' => null, 'distinctFrom' => $stored->key()];
		}
		// The tile carries another country than this holiday, so only a link makes the panel compare them.
		return [...$route, 'linkTo' => $stored];
	}

	/**
	 * The tile of the name that takes the proposal. When every one carries only other countries, the
	 * agent is asked; answered "distinct", no tile takes it and a new one is made.
	 *
	 * @param non-empty-list<HolidayImportCandidate> $matching
	 * @param array<int, array<string, int>> $tileCountries
	 * @return array{tile: ?HolidayImportCandidate, conflictWith: ?string}|SubmissionResult
	 */
	private function pickAmongTiles(
		AgentAccount      $agent,
		AgentProposal     $proposal,
		array             $matching,
		array             $tileCountries,
		?string           $conflictWith,
		DateTimeImmutable $now
	): array|SubmissionResult
	{
		$tile = $this->routeAmongTiles($matching, $tileCountries, $proposal->details->countryCode);
		if ($tile !== null) {
			return ['tile' => $tile, 'conflictWith' => $conflictWith];
		}
		$best = $matching[0];
		$answer = $proposal->conflictAnswer;
		if ($answer === null) {
			$this->record($agent, $proposal, SubmissionVerdict::CONFLICT, null, $now, 'tile:' . $best->id);
			return new SubmissionResult(SubmissionVerdict::CONFLICT, $best->name, null, [
				'with' => 'proposal',
				'name' => $best->name,
				'countries' => $this->countryViews(array_keys($tileCountries[$best->id] ?? [])),
			]);
		}
		$conflictWith ??= 'tile:' . $best->id;
		if ($answer->resolution === ConflictResolution::SAME) {
			return ['tile' => $best, 'conflictWith' => $conflictWith];
		}
		return ['tile' => null, 'conflictWith' => $conflictWith];
	}

	/**
	 * Puts the proposal on its tile - a new one when none took it - and records the submission.
	 *
	 * @param array{distinctFrom: ?string, linkTo: ?HolidayCandidate, conflictWith: ?string} $route
	 */
	private function land(AgentAccount $agent, AgentProposal $proposal, ?HolidayImportCandidate $tile, array $route, DateTimeImmutable $now): SubmissionResult
	{
		$verdict = SubmissionVerdict::JOINED;
		if ($tile === null) {
			$tile = new HolidayImportCandidate($proposal->name, $now);
			$this->entityManager->persist($tile);
			$this->entityManager->flush();
			$verdict = SubmissionVerdict::CREATED;
		}
		if ($route['distinctFrom'] !== null) {
			$tile->markDistinctFrom($route['distinctFrom']);
		}
		if ($route['linkTo'] !== null) {
			$tile->link($route['linkTo']->kind, $route['linkTo']->metadataId);
		}
		if (!$this->hasContributedDate($agent, $tile, $proposal->day, $proposal->month)) {
			$tile->addDate($proposal->day, $proposal->month);
		}
		$submission = $this->record($agent, $proposal, $verdict, $tile->id, $now, $route['conflictWith']);

		$matchedName = null;
		if ($verdict === SubmissionVerdict::JOINED) {
			$matchedName = $tile->name;
		}
		return new SubmissionResult($verdict, $matchedName, $submission->id);
	}

	/**
	 * Country codes the submissions on each tile gave, with how many submissions gave each.
	 *
	 * @param list<int> $tileIds
	 * @return array<int, array<string, int>> tile id => [code => count], most given first
	 */
	public function tileCountries(array $tileIds): array
	{
		if ($tileIds === []) {
			return [];
		}
		$rows = $this->entityManager->createQuery(
			'SELECT s.candidateId AS tile, s.countryCode AS code, COUNT(s.id) AS given
			FROM ' . HolidayImportSubmission::class . ' s
			WHERE s.candidateId IN (:ids) AND s.countryCode IS NOT NULL
			GROUP BY s.candidateId, s.countryCode
			ORDER BY given DESC, code ASC'
		)
			->setParameter('ids', $tileIds)
			->getArrayResult();
		$countries = [];
		foreach ($rows as $row) {
			$countries[(int)$row['tile']][(string)$row['code']] = (int)$row['given'];
		}
		return $countries;
	}

	/**
	 * How many tiles the agent contributed to are still waiting for the admin.
	 */
	public function pendingCount(AgentAccount $agent): int
	{
		$ids = $this->entityManager->createQuery(
			'SELECT DISTINCT s.candidateId FROM ' . HolidayImportSubmission::class . ' s
			WHERE s.agent = :agent AND s.candidateId IS NOT NULL'
		)
			->setParameter('agent', $agent)
			->getSingleColumnResult();
		if ($ids === []) {
			return 0;
		}
		return $this->entityManager->getRepository(HolidayImportCandidate::class)->findBy(['id' => $ids])
			|> $this->open(...)
			|> count(...);
	}

	/**
	 * How many tiles still need a decision: the length of `tiles()`, without loading their submissions.
	 */
	public function openCount(): int
	{
		return $this->entityManager->getRepository(HolidayImportCandidate::class)->findAll()
			|> $this->open(...)
			|> count(...);
	}

	/**
	 * @param HolidayImportCandidate[] $candidates
	 * @return list<ImportTile> those of the tiles that still need a decision
	 */
	private function open(array $candidates): array
	{
		if ($candidates === []) {
			return [];
		}
		return array_filter(
			$this->evaluateAll($candidates),
			fn(ImportTile $tile) => $tile->status !== ImportCandidateStatus::RESOLVED
		) |> array_values(...);
	}

	/**
	 * Where each submission stands now. A tile that still exists answers for itself; once it is gone,
	 * the name is looked up the same way the import would - stored, rejected, or neither.
	 *
	 * @param list<HolidayImportSubmission> $submissions
	 * @return array<int, SubmissionFate> by submission id
	 */
	public function fates(array $submissions): array
	{
		if ($submissions === []) {
			return [];
		}
		$tileIds = array_values(array_unique(array_filter(array_map(
			fn(HolidayImportSubmission $submission) => $submission->candidateId,
			$submissions
		), fn(?int $id) => $id !== null)));
		$tilesById = [];
		if ($tileIds !== []) {
			foreach ($this->evaluateAll($this->entityManager->getRepository(HolidayImportCandidate::class)->findBy(['id' => $tileIds])) as $tile) {
				$tilesById[$tile->candidate->id] = $tile;
			}
		}

		$fates = [];
		/** @var list<HolidayImportSubmission> $orphans */
		$orphans = [];
		foreach ($submissions as $submission) {
			if ($submission->verdict === SubmissionVerdict::CONFLICT) {
				$fates[$submission->id] = SubmissionFate::CONFLICT;
				continue;
			}
			$tile = null;
			if ($submission->candidateId !== null) {
				$tile = $tilesById[$submission->candidateId] ?? null;
			}
			if ($tile === null) {
				$orphans[] = $submission;
				continue;
			}
			if ($tile->status === ImportCandidateStatus::RESOLVED) {
				$fates[$submission->id] = SubmissionFate::ADDED;
			} else {
				$fates[$submission->id] = SubmissionFate::PENDING;
			}
		}

		if ($orphans !== []) {
			$holidays = array_map(
				fn(HolidayImportSubmission $submission) => new DatedName($submission->name, $submission->day, $submission->month),
				$orphans
			);
			$rows = $this->diffService->diff($holidays);
			$blacklist = $this->blacklistWithTokens();
			foreach ($orphans as $position => $submission) {
				if ($rows[$position]->status->isStored()) {
					$fates[$submission->id] = SubmissionFate::ADDED;
				} else if (self::bestMatch(HolidayNameMatcher::tokens($submission->name), $blacklist) !== null) {
					$fates[$submission->id] = SubmissionFate::REJECTED;
				} else {
					$fates[$submission->id] = SubmissionFate::REMOVED;
				}
			}
		}
		return $fates;
	}

	/**
	 * @return list<ImportTile> the tiles that still need a decision, in calendar order
	 */
	public function tiles(): array
	{
		$tiles = $this->entityManager->getRepository(HolidayImportCandidate::class)->findAll()
			|> $this->open(...)
			|> $this->withSubmissions(...);
		usort($tiles, function (ImportTile $left, ImportTile $right): int {
			$leftDate = $left->candidate->primaryDate() ?? ['month' => 13, 'day' => 32];
			$rightDate = $right->candidate->primaryDate() ?? ['month' => 13, 'day' => 32];
			$byDate = [$leftDate['month'], $leftDate['day']] <=> [$rightDate['month'], $rightDate['day']];
			if ($byDate !== 0) {
				return $byDate;
			}
			return strcmp($left->candidate->name, $right->candidate->name);
		});
		return $tiles;
	}

	public function tile(HolidayImportCandidate $candidate): ImportTile
	{
		return $this->withSubmissions($this->evaluateAll([$candidate]))[0];
	}

	/**
	 * What "Add" fills into the new holiday form: the date the sources agree on, the country and tags the
	 * agents gave most, the English name, and a source URL - the one the web check found if any,
	 * else the first an agent named, which the form marks as unchecked.
	 */
	public function prefill(HolidayImportCandidate $candidate): ImportPrefill
	{
		$tile = $this->tile($candidate);
		$countries = [];
		$tags = [];
		$agentUrl = null;
		$agentName = null;
		foreach ($tile->submissions as $submission) {
			if ($submission->countryCode !== null) {
				$countries[$submission->countryCode] = ($countries[$submission->countryCode] ?? 0) + 1;
			}
			foreach ($submission->tags ?? [] as $slug) {
				$tags[$slug] = ($tags[$slug] ?? 0) + 1;
			}
			if ($agentUrl === null && $submission->agent !== null && $submission->sourceUrl !== null) {
				$agentUrl = $submission->sourceUrl;
				$agentName = $submission->agent->name;
			}
		}
		arsort($countries);
		arsort($tags);
		$country = null;
		if ($countries !== []) {
			$country = (string)array_key_first($countries);
		}

		$url = self::bestSourceUrl($candidate->verification);
		$urlFromAgent = null;
		if ($url === null && $agentUrl !== null) {
			$url = $agentUrl;
			$urlFromAgent = $agentName;
		}
		$primary = $candidate->primaryDate();
		return new ImportPrefill(
			$candidate->name,
			$primary['day'] ?? null,
			$primary['month'] ?? null,
			$country,
			array_map('strval', array_keys($tags)),
			$tile->nameEn(),
			$url,
			$urlFromAgent
		);
	}

	/**
	 * The URL the web check vouches for: the first one its search really returned that is not another
	 * holiday-calendar blog - those are what the import is checking, not evidence.
	 *
	 * @param array<string, mixed>|null $verification
	 */
	public static function bestSourceUrl(?array $verification): ?string
	{
		foreach ($verification['sources'] ?? [] as $source) {
			if (($source['searched'] ?? false) === true && ($source['kind'] ?? '') !== 'calendar_blog') {
				return (string)$source['url'];
			}
		}
		return null;
	}

	/**
	 * Display names for holiday keys as tiles store them - "fixed:12" / "floating:3" (stored holidays,
	 * their Polish name) and "tile:7" (another tile). A key whose row is gone is left out.
	 *
	 * @param list<string> $keys
	 * @return array<string, string>
	 */
	public function keyNames(array $keys): array
	{
		$ids = ['fixed' => [], 'floating' => [], 'tile' => []];
		foreach ($keys as $key) {
			[$kind, $id] = array_pad(explode(':', $key, 2), 2, '');
			if (isset($ids[$kind]) && ctype_digit($id)) {
				$ids[$kind][] = (int)$id;
			}
		}
		$names = [];
		foreach (HolidayKind::cases() as $kind) {
			if ($ids[$kind->value] === []) {
				continue;
			}
			$rows = $this->entityManager->createQuery(
				'SELECT IDENTITY(h.metadata) AS id, h.name AS name FROM ' . $kind->holidayClass() . ' h
				WHERE h.language = :language AND h.metadata IN (:ids)'
			)
				->setParameter('language', Language::DEFAULT_CODE)
				->setParameter('ids', $ids[$kind->value])
				->getArrayResult();
			foreach ($rows as $row) {
				$names[$kind->value . ':' . $row['id']] = (string)$row['name'];
			}
		}
		if ($ids['tile'] !== []) {
			foreach ($this->entityManager->getRepository(HolidayImportCandidate::class)->findBy(['id' => $ids['tile']]) as $tile) {
				$names['tile:' . $tile->id] = $tile->name;
			}
		}
		return $names;
	}

	public function remove(HolidayImportCandidate $candidate): void
	{
		$this->entityManager->remove($candidate);
		$this->entityManager->flush();
	}

	/**
	 * @throws InvalidArgumentException when the reason needs a comment and none was given
	 */
	public function reject(HolidayImportCandidate $candidate, BlacklistReason $reason, ?string $comment): HolidayBlacklistEntry
	{
		$comment = trim((string)$comment);
		if ($comment === '') {
			$comment = null;
		}
		if ($comment === null && $reason->requiresComment()) {
			throw new InvalidArgumentException('Say why - "Other" needs a comment.');
		}
		if ($comment !== null && mb_strlen($comment) > 1023) {
			throw new InvalidArgumentException('The comment must be at most 1023 characters.');
		}

		$entry = new HolidayBlacklistEntry($candidate->name, $candidate->dates, $reason, $comment, new DateTimeImmutable());
		$this->entityManager->persist($entry);
		$this->entityManager->remove($candidate);
		$this->entityManager->flush();
		return $entry;
	}

	/**
	 * Ignores the date conflicts the tile shows right now - each as the pair of stored and source date,
	 * so a conflict with a date nobody has seen yet still comes back.
	 */
	public function ignoreConflicts(HolidayImportCandidate $candidate): void
	{
		$tile = $this->tile($candidate);
		if ($tile->status !== ImportCandidateStatus::DATE_MISMATCH || $tile->match === null) {
			throw new InvalidArgumentException('This tile has no date conflict to ignore.');
		}
		$pairs = [];
		foreach ($tile->conflictingDates as $date) {
			$pairs[] = HolidayImportCandidate::datePair((int)$tile->match->day, (int)$tile->match->month, $date['day'], $date['month']);
		}
		$candidate->ignorePairs($pairs);
		$this->entityManager->flush();
	}

	/**
	 * Records "this tile is a different holiday from the stored ones its name matched" - the panel's
	 * counterpart of an agent's `distinct` answer. Every fixed holiday the matcher takes for the name
	 * is excluded at once, not only the one shown: a name shared by many countries ("Święto
	 * Niepodległości") would otherwise need one click per country. The tile then ranks without them,
	 * so it can be added as a holiday of its own; a link to one of them is dropped.
	 */
	public function markDistinct(HolidayImportCandidate $candidate): void
	{
		$tile = $this->tile($candidate);
		if ($tile->status !== ImportCandidateStatus::DATE_MISMATCH || $tile->match === null) {
			throw new InvalidArgumentException('This tile has no date conflict to resolve.');
		}
		$keys = [$tile->match->key()];
		$dates = [];
		foreach ($candidate->sortedDates() as $date) {
			$dates[$date['day'] . '.' . $date['month']] = true;
		}
		foreach ($this->evaluator()->sameName(HolidayNameMatcher::tokens($candidate->name)) as $other) {
			// A stored holiday on one of the tile's dates would have resolved it, not conflicted.
			if ($other->kind === 'fixed' && !isset($dates[$other->day . '.' . $other->month])) {
				$keys[] = $other->key();
			}
		}
		if ($candidate->isLinked()
			&& in_array(TileEvaluator::key((string)$candidate->linkedKind, (int)$candidate->linkedMetadataId), $keys, true)) {
			$candidate->unlink();
		}
		foreach ($keys as $key) {
			$candidate->markDistinctFrom($key);
		}
		$this->entityManager->flush();
	}

	/**
	 * Records "this proposed name is that stored holiday": for names the matcher only found close, and for
	 * a holiday of the same name in another country, which the panel otherwise keeps apart.
	 */
	public function link(HolidayImportCandidate $candidate, string $kind, int $metadataId): void
	{
		if (!$this->evaluator()->has(TileEvaluator::key($kind, $metadataId))) {
			throw new InvalidArgumentException('That holiday does not exist.');
		}
		$candidate->link($kind, $metadataId);
		// "This is it" on a holiday the tile was declared different from overrules that answer.
		$candidate->forgetDistinctFrom(TileEvaluator::key($kind, $metadataId));
		$this->entityManager->flush();
	}

	/**
	 * Links every tile that a stored holiday settles by name alone. Call it before the holiday's Polish name
	 * or country changes: afterwards the name or the country would no longer match and a proposal settled
	 * long ago would come back as a new one. The caller flushes, together with that change.
	 */
	public function keepSettled(HolidayKind $kind, int $metadataId): void
	{
		$tiles = array_filter(
			$this->entityManager->getRepository(HolidayImportCandidate::class)->findAll(),
			fn(HolidayImportCandidate $tile) => !$tile->isLinked()
		) |> array_values(...);
		if ($tiles === []) {
			return;
		}
		$key = TileEvaluator::key($kind->value, $metadataId);
		foreach ($this->evaluateAll($tiles) as $tile) {
			if ($tile->status === ImportCandidateStatus::RESOLVED && $tile->match?->key() === $key) {
				$tile->candidate->link($kind->value, $metadataId);
			}
		}
	}

	public function restore(HolidayBlacklistEntry $entry): void
	{
		$this->entityManager->remove($entry);
		$this->entityManager->flush();
	}

	/**
	 * The stored holidays as they are now, ready to evaluate tiles against.
	 */
	public function evaluator(): TileEvaluator
	{
		return new TileEvaluator($this->diffService->candidates());
	}

	/**
	 * @param HolidayImportCandidate[] $tiles
	 * @return list<ImportTile> in the same order, each with the countries its submissions gave
	 */
	private function evaluateAll(array $tiles, ?TileEvaluator $evaluator = null): array
	{
		$evaluator ??= $this->evaluator();
		// A tile not flushed yet has no id - and no submissions, so no country, yet.
		$ids = [];
		foreach ($tiles as $tile) {
			if (isset($tile->id)) {
				$ids[] = $tile->id;
			}
		}
		$countries = $this->tileCountries($ids);
		return array_map(
			fn(HolidayImportCandidate $tile) => $evaluator->evaluate($tile, array_keys($countries[self::idOrLast($tile)] ?? [])),
			$tiles
		) |> array_values(...);
	}

	/**
	 * Attaches to each tile who submitted it, with one query for all.
	 *
	 * @param list<ImportTile> $tiles
	 * @return list<ImportTile>
	 */
	private function withSubmissions(array $tiles): array
	{
		if ($tiles === []) {
			return [];
		}
		$ids = array_map(fn(ImportTile $tile) => $tile->candidate->id, $tiles);
		/** @var list<HolidayImportSubmission> $rows */
		$rows = $this->entityManager->createQuery(
			'SELECT s, agent, admin FROM ' . HolidayImportSubmission::class . ' s
			LEFT JOIN s.agent agent
			LEFT JOIN s.admin admin
			WHERE s.candidateId IN (:ids)
			ORDER BY s.createdAt ASC, s.id ASC'
		)
			->setParameter('ids', $ids)
			->getResult();
		$byTile = [];
		foreach ($rows as $row) {
			$byTile[$row->candidateId][] = $row;
		}
		return array_map(
			fn(ImportTile $tile) => $tile->withSubmissions($byTile[$tile->candidate->id] ?? []),
			$tiles
		);
	}

	private function hasContributedDate(AgentAccount $agent, HolidayImportCandidate $tile, int $day, int $month): bool
	{
		$count = (int)$this->entityManager->createQuery(
			'SELECT COUNT(s.id) FROM ' . HolidayImportSubmission::class . ' s
			WHERE s.agent = :agent AND s.candidateId = :tile AND s.day = :day AND s.month = :month'
		)
			->setParameter('agent', $agent)
			->setParameter('tile', $tile->id)
			->setParameter('day', $day)
			->setParameter('month', $month)
			->getSingleScalarResult();
		return $count > 0;
	}

	private function record(
		AgentAccount      $agent,
		AgentProposal     $proposal,
		SubmissionVerdict $verdict,
		?int              $candidateId,
		DateTimeImmutable $now,
		?string           $conflictWith
	): HolidayImportSubmission
	{
		$submission = new HolidayImportSubmission(
			$agent,
			null,
			$proposal->name,
			$proposal->day,
			$proposal->month,
			$proposal->sourceUrl,
			$verdict,
			$candidateId,
			$now
		);
		$submission->attachDetails($proposal->details);
		// An answer counts only to a question that was asked: sent where nothing conflicted, it refers to
		// nothing and would show in the panel as a decision about no holiday.
		$answer = null;
		if ($verdict !== SubmissionVerdict::CONFLICT && $conflictWith !== null) {
			$answer = $proposal->conflictAnswer;
		}
		$submission->attachConflict($answer, $conflictWith);
		$this->entityManager->persist($submission);
		$this->entityManager->flush();
		return $submission;
	}

	/**
	 * Tiles whose name the matcher considers the same, best match first; on a tie the older tile first,
	 * so a name shared by two tiles lands on the original.
	 *
	 * @param string[] $tokens
	 * @return list<HolidayImportCandidate>
	 */
	private function matchingTiles(array $tokens): array
	{
		$scored = [];
		foreach ($this->entityManager->getRepository(HolidayImportCandidate::class)->findAll() as $tile) {
			$score = HolidayNameMatcher::scoreTokens($tokens, HolidayNameMatcher::tokens($tile->name));
			if ($score >= HolidayNameMatcher::MATCH_THRESHOLD) {
				$scored[] = ['tile' => $tile, 'score' => $score];
			}
		}
		usort($scored, function (array $left, array $right): int {
			if ($left['score'] !== $right['score']) {
				return $right['score'] <=> $left['score'];
			}
			return [$left['tile']->createdAt, $left['tile']->id] <=> [$right['tile']->createdAt, $right['tile']->id];
		});
		return array_map(fn(array $entry) => $entry['tile'], $scored);
	}

	/**
	 * Which of the tiles sharing the name takes a proposal: without a country the oldest one; with a
	 * country the one that already carries it, else one that carries no country at all. Null when every
	 * one carries only other countries - a conflict for the agent to answer.
	 *
	 * @param list<HolidayImportCandidate> $matching
	 * @param array<int, array<string, int>> $tileCountries
	 */
	private function routeAmongTiles(array $matching, array $tileCountries, ?string $country): ?HolidayImportCandidate
	{
		if ($country === null) {
			$oldest = $matching;
			usort($oldest, fn(HolidayImportCandidate $left, HolidayImportCandidate $right) => [$left->createdAt, $left->id] <=> [$right->createdAt, $right->id]);
			return $oldest[0];
		}
		foreach ($matching as $tile) {
			if (isset($tileCountries[$tile->id][$country])) {
				return $tile;
			}
		}
		foreach ($matching as $tile) {
			if (($tileCountries[$tile->id] ?? []) === []) {
				return $tile;
			}
		}
		return null;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function storedConflict(HolidayCandidate $stored): array
	{
		$conflict = [
			'with' => 'holiday',
			'kind' => $stored->kind,
			'id' => $stored->metadataId,
			'name' => $stored->name,
		];
		if ($stored->kind === 'fixed') {
			$conflict['day'] = $stored->day;
			$conflict['month'] = $stored->month;
		}
		$conflict['countries'] = $this->countryViews([(string)$stored->countryCode]);
		return $conflict;
	}

	/**
	 * @param list<string> $codes
	 * @return list<array{code: string, name: string}>
	 */
	private function countryViews(array $codes): array
	{
		if ($codes === []) {
			return [];
		}
		$names = [];
		foreach ($this->entityManager->getRepository(Country::class)->findBy(['isoCode' => $codes]) as $country) {
			$names[$country->isoCode] = $country->englishName;
		}
		return array_map(fn(string $code) => ['code' => $code, 'name' => $names[$code] ?? $code], $codes);
	}

	/**
	 * @return list<array{item: HolidayBlacklistEntry, tokens: string[]}>
	 */
	private function blacklistWithTokens(): array
	{
		$entries = [];
		foreach ($this->entityManager->getRepository(HolidayBlacklistEntry::class)->findAll() as $entry) {
			$entries[] = ['item' => $entry, 'tokens' => HolidayNameMatcher::tokens($entry->name)];
		}
		return $entries;
	}

	/**
	 * The item whose name the matcher considers the same as `$tokens`, the closest one when several do.
	 *
	 * @template T of object
	 * @param string[] $tokens
	 * @param list<array{item: T, tokens: string[]}> $items
	 * @return T|null
	 */
	private static function bestMatch(array $tokens, array $items): ?object
	{
		$best = null;
		$bestScore = 0.0;
		foreach ($items as $item) {
			$score = HolidayNameMatcher::scoreTokens($tokens, $item['tokens']);
			if ($score >= HolidayNameMatcher::MATCH_THRESHOLD && $score > $bestScore) {
				$bestScore = $score;
				$best = $item['item'];
			}
		}
		return $best;
	}

	private static function idOrLast(HolidayImportCandidate $tile): int
	{
		if (isset($tile->id)) {
			return $tile->id;
		}
		return PHP_INT_MAX;
	}

	/**
	 * The stored holiday the proposal is compared with. The diff ranks by name alone; with a country,
	 * that country's holiday of the name is the one, not whichever country's sorts first. A name already
	 * stored for two or more countries and none of the proposal's is compared with nothing: it is shared,
	 * so another country is another holiday, and asking the agent about one of them - whichever the matcher
	 * ranked first - would be a question about a random country.
	 *
	 * @param string[] $tokens
	 * @return array{stored: ?HolidayCandidate, dateDiffers: bool}
	 */
	private function storedFor(AgentProposal $proposal, array $tokens): array
	{
		$candidates = $this->diffService->candidates();
		$row = $this->diffService->diff([new DatedName($proposal->name, $proposal->day, $proposal->month)], $candidates)[0];
		if (!$row->status->isStored()) {
			return ['stored' => null, 'dateDiffers' => false];
		}
		$country = $proposal->details->countryCode;
		if ($country === null) {
			return ['stored' => $row->candidate, 'dateDiffers' => $row->status === HolidayDiffStatus::DATE_MISMATCH];
		}
		$sameName = (new TileEvaluator($candidates))->sameName($tokens);
		$own = self::ownCountry($sameName, $country, $proposal->day, $proposal->month);
		if ($own !== null) {
			$dateDiffers = $own->kind === 'fixed' && ($own->day !== $proposal->day || $own->month !== $proposal->month);
			return ['stored' => $own, 'dateDiffers' => $dateDiffers];
		}
		if (self::sharedByCountries($sameName)) {
			return ['stored' => null, 'dateDiffers' => false];
		}
		return ['stored' => $row->candidate, 'dateDiffers' => $row->status === HolidayDiffStatus::DATE_MISMATCH];
	}

	/**
	 * Whether the stored holidays of a name belong to two or more countries and none is international.
	 * An international one could be the same holiday as anyone's, so it keeps the question.
	 *
	 * @param list<HolidayCandidate> $sameName
	 */
	private static function sharedByCountries(array $sameName): bool
	{
		$countries = [];
		foreach ($sameName as $candidate) {
			if ($candidate->countryCode === null) {
				return false;
			}
			$countries[$candidate->countryCode] = true;
		}
		return count($countries) >= 2;
	}

	/**
	 * Among the stored holidays of a name, the one of this country - on this date if there are several.
	 *
	 * @param list<HolidayCandidate> $sameName
	 */
	private static function ownCountry(array $sameName, string $country, int $day, int $month): ?HolidayCandidate
	{
		$own = null;
		foreach ($sameName as $candidate) {
			if ($candidate->countryCode !== $country) {
				continue;
			}
			if ($candidate->day === $day && $candidate->month === $month) {
				return $candidate;
			}
			$own ??= $candidate;
		}
		return $own;
	}
}
