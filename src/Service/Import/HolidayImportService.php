<?php

namespace App\Service\Import;

use App\DTO\AgentProposal;
use App\DTO\HolidayCandidate;
use App\DTO\ImportResult;
use App\DTO\ImportPrefill;
use App\DTO\ImportTile;
use App\DTO\ParsedHoliday;
use App\DTO\ProposalDescription;
use App\DTO\SubmissionResult;
use App\Entity\AdminUser;
use App\Entity\AgentAccount;
use App\Entity\Country;
use App\Entity\FixedHoliday;
use App\Entity\FloatingHoliday;
use App\Entity\HolidayBlacklistEntry;
use App\Entity\HolidayImportCandidate;
use App\Entity\HolidayImportDescription;
use App\Entity\HolidayImportSubmission;
use App\Entity\Language;
use App\Enum\BlacklistReason;
use App\Enum\ConflictResolution;
use App\Enum\HolidayDiffStatus;
use App\Enum\ImportCandidateStatus;
use App\Enum\SubmissionFate;
use App\Enum\SubmissionVerdict;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;

/**
 * The import page's model: turns a pasted holiday list into persistent tiles, and works out on every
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
 * Two ways in, one set of tiles: an admin pasting a list (`import`) and an agent submitting one
 * holiday (`submit`). Each holiday that reaches a tile is recorded as a HolidayImportSubmission, which
 * is what the tile shows as "who added it".
 */
class HolidayImportService
{
	/** How many close stored names an ambiguous tile offers as "this is it". */
	public const int MAX_ALTERNATIVES = 3;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly HolidayDiffService     $diffService,
		private readonly HolidayTextParser      $parser,
	)
	{
	}

	/**
	 * @param AdminUser|null $pastedBy recorded as the submitter of every line that reaches a tile
	 */
	public function import(string $text, ?AdminUser $pastedBy = null): ImportResult
	{
		$candidates = $this->diffService->candidates();
		$rows = $this->diffService->diff($this->parser->parse($text), $candidates);
		$blacklist = $this->blacklistWithTokens();

		/** @var list<array{item: HolidayImportCandidate, tokens: string[]}> $tiles */
		$tiles = [];
		foreach ($this->entityManager->getRepository(HolidayImportCandidate::class)->findAll() as $tile) {
			$tiles[] = ['item' => $tile, 'tokens' => HolidayNameMatcher::tokens($tile->name)];
		}

		$created = 0;
		$merged = 0;
		$alreadyStored = 0;
		$blacklisted = [];
		$unparsed = [];
		// A date counts once per paste: a source listing the same holiday twice is one source.
		$seenThisPaste = [];
		/** @var list<array{tile: HolidayImportCandidate, parsed: ParsedHoliday, verdict: SubmissionVerdict}> $landed */
		$landed = [];

		foreach ($rows as $row) {
			$parsed = $row->parsed;
			if ($row->status === HolidayDiffStatus::UNPARSED) {
				$unparsed[] = ['line' => $parsed->lineNumber, 'text' => $parsed->rawLine];
				continue;
			}
			if ($row->status === HolidayDiffStatus::EXACT || $row->status === HolidayDiffStatus::FLOATING_MATCH) {
				$alreadyStored++;
				continue;
			}

			$tokens = HolidayNameMatcher::tokens($parsed->name);
			$entry = self::bestMatch($tokens, $blacklist);
			if ($entry !== null) {
				$blacklisted[] = [
					'name' => $parsed->name,
					'rejected_as' => $entry->name,
					'reason' => $entry->reason->label(),
				];
				continue;
			}

			$tile = self::oldestMatch($tokens, $tiles);
			if ($tile === null) {
				$tile = new HolidayImportCandidate($parsed->name, new DateTimeImmutable());
				$this->entityManager->persist($tile);
				$tiles[] = ['item' => $tile, 'tokens' => $tokens];
				$created++;
				$landed[] = ['tile' => $tile, 'parsed' => $parsed, 'verdict' => SubmissionVerdict::CREATED];
			} else {
				$merged++;
				$landed[] = ['tile' => $tile, 'parsed' => $parsed, 'verdict' => SubmissionVerdict::JOINED];
			}

			$seenKey = spl_object_id($tile) . '|' . HolidayImportCandidate::dateKey((int)$parsed->day, (int)$parsed->month);
			if (!isset($seenThisPaste[$seenKey])) {
				$seenThisPaste[$seenKey] = true;
				$tile->addDate((int)$parsed->day, (int)$parsed->month);
			}
		}

		$this->pruneResolved(array_column($tiles, 'item'), $candidates);
		$this->entityManager->flush();

		if ($pastedBy !== null && $landed !== []) {
			// After the flush: a new tile has no id before it, and the submission refers to it by id.
			$now = new DateTimeImmutable();
			foreach ($landed as $entry) {
				$tile = $entry['tile'];
				if (!$this->entityManager->contains($tile)) {
					continue;
				}
				$this->entityManager->persist(new HolidayImportSubmission(
					null,
					$pastedBy,
					$entry['parsed']->name,
					(int)$entry['parsed']->day,
					(int)$entry['parsed']->month,
					null,
					$entry['verdict'],
					$tile->id,
					$now
				));
			}
			$this->entityManager->flush();
		}

		return new ImportResult($created, $merged, $alreadyStored, $blacklisted, $unparsed);
	}

	/**
	 * One holiday from an agent: lands on a tile exactly as a pasted line would, except that the date
	 * counts once per agent and tile - agents read the same blogs, so the same agent repeating itself
	 * is not a second source.
	 *
	 * The matcher compares names only, so a name shared by holidays of different countries ("Dzień
	 * Niepodległości") is put to the agent as a conflict whenever both sides name a country and they
	 * differ - against a stored holiday, or against tiles that only carry other countries. The agent
	 * answers by sending the proposal again with `same` or `distinct`; one answer covers the submission.
	 */
	public function submit(AgentAccount $agent, AgentProposal $proposal): SubmissionResult
	{
		$name = $proposal->name;
		$day = $proposal->day;
		$month = $proposal->month;
		$country = $proposal->details->countryCode;
		$answer = $proposal->conflictAnswer;

		$candidates = $this->diffService->candidates();
		$row = $this->diffService->diff([new ParsedHoliday(0, $name, $name, $day, $month)], $candidates)[0];
		$now = new DateTimeImmutable();
		$tokens = HolidayNameMatcher::tokens($name);
		$matching = $this->matchingTiles($tokens);
		$tileCountries = $this->tileCountries(array_map(fn(HolidayImportCandidate $tile) => $tile->id, $matching));

		$stored = null;
		if (in_array($row->status, [HolidayDiffStatus::EXACT, HolidayDiffStatus::FLOATING_MATCH, HolidayDiffStatus::DATE_MISMATCH], true)) {
			$stored = $row->candidate;
		}

		$distinctFrom = null;
		$extraDistinct = [];
		$conflictWith = null;
		$preferred = null;
		if ($stored !== null && $country !== null && $stored->countryCode !== null && $stored->countryCode !== $country) {
			// A tile already declared a different holiday from this one, for this country, takes the
			// proposal without asking again - otherwise every agent would be asked the same question.
			foreach ($matching as $tile) {
				if ($tile->isDistinctFrom($stored->key()) && isset($tileCountries[$tile->id][$country])) {
					$preferred = $tile;
					break;
				}
			}
			if ($preferred !== null) {
				$distinctFrom = $stored->key();
				$stored = null;
			} elseif ($answer === null) {
				$this->record($agent, $proposal, SubmissionVerdict::CONFLICT, null, $now, $stored->key());
				return new SubmissionResult(SubmissionVerdict::CONFLICT, $stored->name, null, $this->storedConflict($stored));
			} else {
				$conflictWith = $stored->key();
				if ($answer->resolution === ConflictResolution::DISTINCT) {
					// Not just the holiday it was asked about: a name shared by many countries would
					// otherwise match the next one of them on the panel, conflict after conflict.
					$distinctFrom = $stored->key();
					foreach (self::sameName($tokens, $candidates) as $other) {
						if ($other->countryCode !== null && $other->countryCode !== $country) {
							$extraDistinct[] = $other->key();
						}
					}
					$stored = null;
				}
			}
		}

		if ($stored !== null && $row->status !== HolidayDiffStatus::DATE_MISMATCH) {
			$this->record($agent, $proposal, SubmissionVerdict::EXISTS, null, $now, $conflictWith);
			return new SubmissionResult(SubmissionVerdict::EXISTS, $stored->name);
		}

		if (self::bestMatch($tokens, $this->blacklistWithTokens()) !== null) {
			$this->record($agent, $proposal, SubmissionVerdict::REJECTED, null, $now, $conflictWith);
			return new SubmissionResult(SubmissionVerdict::REJECTED);
		}

		$tile = $preferred;
		if ($tile === null && $matching !== []) {
			$tile = $this->routeAmongTiles($matching, $tileCountries, $country);
			if ($tile === null) {
				// Every tile of that name carries only other countries.
				$best = $matching[0];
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
					$tile = $best;
				}
			}
		}

		$verdict = SubmissionVerdict::JOINED;
		if ($tile === null) {
			$tile = new HolidayImportCandidate($name, $now);
			$this->entityManager->persist($tile);
			$this->entityManager->flush();
			$verdict = SubmissionVerdict::CREATED;
		}
		if ($distinctFrom !== null) {
			$tile->markDistinctFrom($distinctFrom);
		}
		foreach ($extraDistinct as $key) {
			$tile->markDistinctFrom($key);
		}
		if (!$this->hasContributedDate($agent, $tile, $day, $month)) {
			$tile->addDate($day, $month);
		}
		$submission = $this->record($agent, $proposal, $verdict, $tile->id, $now, $conflictWith);

		$current = $this->currentDescription($tile->id);
		$description = $proposal->details->description;
		if ($description !== null && $current === null) {
			$current = new HolidayImportDescription($tile->id, 1, $agent, $submission->id, $description, $now);
			$this->entityManager->persist($current);
			$this->entityManager->flush();
		}

		$matchedName = null;
		if ($verdict === SubmissionVerdict::JOINED) {
			$matchedName = $tile->name;
		}
		// Shown only when someone else wrote it: that is when there is something to merge.
		$shown = null;
		if ($current !== null && $current->submissionId !== $submission->id) {
			$shown = $current;
		}
		return new SubmissionResult($verdict, $matchedName, $submission->id, null, $shown);
	}

	/**
	 * A merged description from an agent, accepted only on top of the version it merged.
	 *
	 * @throws DescriptionConflictException when the tile has moved on, carrying its current description
	 * @throws InvalidArgumentException when the submission is not the agent's or its tile is gone
	 */
	public function mergeDescription(AgentAccount $agent, int $submissionId, int $baseVersion, ProposalDescription $description): HolidayImportDescription
	{
		$submission = $this->entityManager->getRepository(HolidayImportSubmission::class)->find($submissionId);
		if ($submission === null || $submission->agent?->id !== $agent->id || $submission->candidateId === null) {
			throw new InvalidArgumentException('No proposal of yours with that id reached a tile.');
		}
		$tile = $this->entityManager->getRepository(HolidayImportCandidate::class)->find($submission->candidateId);
		if ($tile === null || $this->tile($tile)->status === ImportCandidateStatus::RESOLVED) {
			throw new InvalidArgumentException('That holiday is no longer waiting for review.');
		}
		$current = $this->currentDescription($tile->id);
		$currentVersion = 0;
		if ($current !== null) {
			$currentVersion = $current->version;
		}
		if ($baseVersion !== $currentVersion) {
			throw new DescriptionConflictException($current);
		}
		$merged = new HolidayImportDescription($tile->id, $currentVersion + 1, $agent, null, $description, new DateTimeImmutable());
		$this->entityManager->persist($merged);
		$this->entityManager->flush();
		return $merged;
	}

	public function currentDescription(int $candidateId): ?HolidayImportDescription
	{
		return $this->entityManager->getRepository(HolidayImportDescription::class)
			->findOneBy(['candidateId' => $candidateId], ['version' => 'DESC']);
	}

	/**
	 * @return list<HolidayImportDescription> every version, oldest first
	 */
	public function descriptionVersions(int $candidateId): array
	{
		return $this->entityManager->getRepository(HolidayImportDescription::class)
			->findBy(['candidateId' => $candidateId], ['version' => 'ASC']);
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
		$candidates = $this->diffService->candidates();
		$index = self::index($candidates);
		$pending = 0;
		foreach ($this->entityManager->getRepository(HolidayImportCandidate::class)->findBy(['id' => $ids]) as $tile) {
			if ($this->evaluate($tile, $candidates, $index)->status !== ImportCandidateStatus::RESOLVED) {
				$pending++;
			}
		}
		return $pending;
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
		$candidates = $this->diffService->candidates();
		$index = self::index($candidates);

		$tileIds = array_values(array_unique(array_filter(array_map(
			fn(HolidayImportSubmission $submission) => $submission->candidateId,
			$submissions
		), fn(?int $id) => $id !== null)));
		$tilesById = [];
		if ($tileIds !== []) {
			foreach ($this->entityManager->getRepository(HolidayImportCandidate::class)->findBy(['id' => $tileIds]) as $tile) {
				$tilesById[$tile->id] = $tile;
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
			if ($this->evaluate($tile, $candidates, $index)->status === ImportCandidateStatus::RESOLVED) {
				$fates[$submission->id] = SubmissionFate::ADDED;
			} else {
				$fates[$submission->id] = SubmissionFate::PENDING;
			}
		}

		if ($orphans !== []) {
			$parsed = array_map(
				fn(HolidayImportSubmission $submission) => new ParsedHoliday(0, $submission->name, $submission->name, $submission->day, $submission->month),
				$orphans
			);
			$rows = $this->diffService->diff($parsed, $candidates);
			$blacklist = $this->blacklistWithTokens();
			foreach ($orphans as $position => $submission) {
				$status = $rows[$position]->status;
				if ($status === HolidayDiffStatus::EXACT
					|| $status === HolidayDiffStatus::FLOATING_MATCH
					|| $status === HolidayDiffStatus::DATE_MISMATCH) {
					$fates[$submission->id] = SubmissionFate::ADDED;
				} elseif (self::bestMatch(HolidayNameMatcher::tokens($submission->name), $blacklist) !== null) {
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
		$candidates = $this->diffService->candidates();
		$index = self::index($candidates);
		$tiles = [];
		foreach ($this->entityManager->getRepository(HolidayImportCandidate::class)->findAll() as $candidate) {
			$tile = $this->evaluate($candidate, $candidates, $index);
			if ($tile->status !== ImportCandidateStatus::RESOLVED) {
				$tiles[] = $tile;
			}
		}
		$tiles = $this->withSubmissions($tiles);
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
		$candidates = $this->diffService->candidates();
		return $this->withSubmissions([$this->evaluate($candidate, $candidates, self::index($candidates))])[0];
	}

	/**
	 * What "Add" fills into the new holiday form: the date the sources agree on, the country and tags the
	 * agents gave most, the merged description, and a source URL - the one the web check found if any,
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
			$tile->currentDescription(),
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
		foreach (['fixed' => FixedHoliday::class, 'floating' => FloatingHoliday::class] as $kind => $class) {
			if ($ids[$kind] === []) {
				continue;
			}
			$rows = $this->entityManager->createQuery(
				'SELECT IDENTITY(h.metadata) AS id, h.name AS name FROM ' . $class . ' h
				WHERE h.language = :language AND h.metadata IN (:ids)'
			)
				->setParameter('language', Language::DEFAULT_CODE)
				->setParameter('ids', $ids[$kind])
				->getArrayResult();
			foreach ($rows as $row) {
				$names[$kind . ':' . $row['id']] = (string)$row['name'];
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
		foreach (self::sameName(HolidayNameMatcher::tokens($candidate->name), $this->diffService->candidates()) as $other) {
			// A stored holiday on one of the tile's dates would have resolved it, not conflicted.
			if ($other->kind === 'fixed' && !isset($dates[$other->day . '.' . $other->month])) {
				$keys[] = $other->key();
			}
		}
		if ($candidate->isLinked()
			&& in_array(self::key((string)$candidate->linkedKind, (int)$candidate->linkedMetadataId), $keys, true)) {
			$candidate->unlink();
		}
		foreach ($keys as $key) {
			$candidate->markDistinctFrom($key);
		}
		$this->entityManager->flush();
	}

	/**
	 * Records "this pasted name is that stored holiday", for names the matcher only found close.
	 */
	public function link(HolidayImportCandidate $candidate, string $kind, int $metadataId): void
	{
		$index = self::index($this->diffService->candidates());
		if (!isset($index[self::key($kind, $metadataId)])) {
			throw new InvalidArgumentException('That holiday does not exist.');
		}
		$candidate->link($kind, $metadataId);
		$this->entityManager->flush();
	}

	public function restore(HolidayBlacklistEntry $entry): void
	{
		$this->entityManager->remove($entry);
		$this->entityManager->flush();
	}

	/**
	 * @param HolidayCandidate[] $candidates
	 * @param array<string, HolidayCandidate> $index
	 */
	private function evaluate(HolidayImportCandidate $tile, array $candidates, array $index): ImportTile
	{
		$match = null;
		if ($tile->isLinked()) {
			// A link to a holiday deleted since falls back to matching by name.
			$match = $index[self::key((string)$tile->linkedKind, (int)$tile->linkedMetadataId)] ?? null;
		}

		if ($match === null) {
			$ranked = self::rank($tile, $candidates);
			$best = $ranked[0] ?? null;
			if ($best === null || $best['score'] < HolidayNameMatcher::CANDIDATE_THRESHOLD) {
				return new ImportTile($tile, ImportCandidateStatus::MISSING);
			}
			if ($best['score'] < HolidayNameMatcher::MATCH_THRESHOLD) {
				$alternatives = array_values(array_filter(
					array_slice($ranked, 0, self::MAX_ALTERNATIVES),
					fn(array $entry) => $entry['score'] >= HolidayNameMatcher::CANDIDATE_THRESHOLD
				));
				return new ImportTile($tile, ImportCandidateStatus::AMBIGUOUS, null, $alternatives);
			}
			$match = $best['candidate'];
		}

		if ($match->kind === 'floating') {
			// A floating holiday has no single date a source could contradict.
			return new ImportTile($tile, ImportCandidateStatus::RESOLVED, $match);
		}

		$conflicts = [];
		foreach ($tile->sortedDates() as $date) {
			if ($date['day'] === $match->day && $date['month'] === $match->month) {
				continue;
			}
			$pair = HolidayImportCandidate::datePair((int)$match->day, (int)$match->month, $date['day'], $date['month']);
			if (!$tile->isPairIgnored($pair)) {
				$conflicts[] = $date;
			}
		}
		if ($conflicts === []) {
			return new ImportTile($tile, ImportCandidateStatus::RESOLVED, $match);
		}
		return new ImportTile($tile, ImportCandidateStatus::DATE_MISMATCH, $match, [], $conflicts);
	}

	/**
	 * @param HolidayCandidate[] $candidates
	 * @return list<array{candidate: HolidayCandidate, score: float}> best first; on equal scores a
	 *         stored holiday on the tile's main date wins, so the order never depends on load order
	 */
	private static function rank(HolidayImportCandidate $tile, array $candidates): array
	{
		$tokens = HolidayNameMatcher::tokens($tile->name);
		$primary = $tile->primaryDate();
		$ranked = [];
		foreach ($candidates as $candidate) {
			if ($tile->isDistinctFrom($candidate->key())) {
				continue;
			}
			$score = HolidayNameMatcher::scoreTokens($tokens, $candidate->tokens);
			if ($score <= 0.0) {
				continue;
			}
			$sameDate = $primary !== null && $candidate->day === $primary['day'] && $candidate->month === $primary['month'];
			$ranked[] = ['candidate' => $candidate, 'score' => $score, 'same_date' => $sameDate];
		}
		usort($ranked, function (array $left, array $right): int {
			if ($left['score'] !== $right['score']) {
				return $right['score'] <=> $left['score'];
			}
			return $right['same_date'] <=> $left['same_date'];
		});
		return array_map(fn(array $entry) => ['candidate' => $entry['candidate'], 'score' => $entry['score']], $ranked);
	}

	/**
	 * Deletes the tiles whose holiday is now stored with nothing left to decide, unless the row
	 * remembers a decision (an alias, an ignored conflict) the next paste of the same source needs.
	 *
	 * @param HolidayImportCandidate[] $tiles
	 * @param HolidayCandidate[] $candidates
	 */
	private function pruneResolved(array $tiles, array $candidates): void
	{
		$index = self::index($candidates);
		foreach ($tiles as $tile) {
			if ($tile->holdsDecision()) {
				continue;
			}
			if ($this->evaluate($tile, $candidates, $index)->status === ImportCandidateStatus::RESOLVED) {
				$this->entityManager->remove($tile);
			}
		}
	}

	/**
	 * Attaches to each tile who submitted it and its description versions, with one query each for all.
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
		$descriptionsByTile = [];
		foreach ($this->entityManager->getRepository(HolidayImportDescription::class)->findBy(['candidateId' => $ids], ['version' => 'ASC']) as $description) {
			$descriptionsByTile[$description->candidateId][] = $description;
		}
		return array_map(
			fn(ImportTile $tile) => $tile->withSubmissions($byTile[$tile->candidate->id] ?? [], $descriptionsByTile[$tile->candidate->id] ?? []),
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

	/**
	 * The oldest tile the matcher considers the same: a paste carries no country, so when an agent split
	 * one name into tiles of different countries, the original takes the pasted line.
	 *
	 * @param string[] $tokens
	 * @param list<array{item: HolidayImportCandidate, tokens: string[]}> $tiles
	 */
	private static function oldestMatch(array $tokens, array $tiles): ?HolidayImportCandidate
	{
		$oldest = null;
		foreach ($tiles as $entry) {
			if (HolidayNameMatcher::scoreTokens($tokens, $entry['tokens']) < HolidayNameMatcher::MATCH_THRESHOLD) {
				continue;
			}
			$tile = $entry['item'];
			if ($oldest === null || self::isOlder($tile, $oldest)) {
				$oldest = $tile;
			}
		}
		return $oldest;
	}

	/**
	 * A tile created during this paste has no id yet; it is newer than any stored one.
	 */
	private static function isOlder(HolidayImportCandidate $tile, HolidayImportCandidate $than): bool
	{
		if ($tile->createdAt != $than->createdAt) {
			return $tile->createdAt < $than->createdAt;
		}
		return self::idOrLast($tile) < self::idOrLast($than);
	}

	private static function idOrLast(HolidayImportCandidate $tile): int
	{
		if (isset($tile->id)) {
			return $tile->id;
		}
		return PHP_INT_MAX;
	}

	/**
	 * @param HolidayCandidate[] $candidates
	 * @return array<string, HolidayCandidate>
	 */
	/**
	 * @param list<string> $tokens
	 * @param HolidayCandidate[] $candidates
	 * @return list<HolidayCandidate> the stored holidays the matcher takes for this name
	 */
	private static function sameName(array $tokens, array $candidates): array
	{
		return array_values(array_filter(
			$candidates,
			fn(HolidayCandidate $candidate) => HolidayNameMatcher::scoreTokens($tokens, $candidate->tokens) >= HolidayNameMatcher::MATCH_THRESHOLD
		));
	}

	/**
	 * @param list<string> $keys
	 * @return array<string, HolidayCandidate> the stored holidays behind these keys, for showing their date and country
	 */
	public function storedHolidays(array $keys): array
	{
		$index = self::index($this->diffService->candidates());
		return array_intersect_key($index, array_flip($keys));
	}

	private static function index(array $candidates): array
	{
		$index = [];
		foreach ($candidates as $candidate) {
			$index[self::key($candidate->kind, $candidate->metadataId)] = $candidate;
		}
		return $index;
	}

	private static function key(string $kind, int $metadataId): string
	{
		return $kind . ':' . $metadataId;
	}
}
