<?php

namespace App\Service\Import;

use App\DTO\HolidayCandidate;
use App\DTO\ImportResult;
use App\DTO\ImportTile;
use App\DTO\ParsedHoliday;
use App\DTO\SubmissionResult;
use App\Entity\AdminUser;
use App\Entity\AgentAccount;
use App\Entity\HolidayBlacklistEntry;
use App\Entity\HolidayImportCandidate;
use App\Entity\HolidayImportSubmission;
use App\Enum\BlacklistReason;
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

			$tile = self::bestMatch($tokens, $tiles);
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
	 */
	public function submit(AgentAccount $agent, string $name, int $day, int $month, string $sourceUrl): SubmissionResult
	{
		$candidates = $this->diffService->candidates();
		$row = $this->diffService->diff([new ParsedHoliday(0, $name, $name, $day, $month)], $candidates)[0];
		$now = new DateTimeImmutable();

		if ($row->status === HolidayDiffStatus::EXACT || $row->status === HolidayDiffStatus::FLOATING_MATCH) {
			$this->record($agent, $name, $day, $month, $sourceUrl, SubmissionVerdict::EXISTS, null, $now);
			return new SubmissionResult(SubmissionVerdict::EXISTS, $row->candidate?->name);
		}

		$tokens = HolidayNameMatcher::tokens($name);
		if (self::bestMatch($tokens, $this->blacklistWithTokens()) !== null) {
			$this->record($agent, $name, $day, $month, $sourceUrl, SubmissionVerdict::REJECTED, null, $now);
			return new SubmissionResult(SubmissionVerdict::REJECTED);
		}

		$tiles = [];
		foreach ($this->entityManager->getRepository(HolidayImportCandidate::class)->findAll() as $tile) {
			$tiles[] = ['item' => $tile, 'tokens' => HolidayNameMatcher::tokens($tile->name)];
		}
		$tile = self::bestMatch($tokens, $tiles);
		$verdict = SubmissionVerdict::JOINED;
		if ($tile === null) {
			$tile = new HolidayImportCandidate($name, $now);
			$this->entityManager->persist($tile);
			$this->entityManager->flush();
			$verdict = SubmissionVerdict::CREATED;
		}
		if (!$this->hasContributedDate($agent, $tile, $day, $month)) {
			$tile->addDate($day, $month);
		}
		$this->record($agent, $name, $day, $month, $sourceUrl, $verdict, $tile->id, $now);

		$matchedName = null;
		if ($verdict === SubmissionVerdict::JOINED) {
			$matchedName = $tile->name;
		}
		return new SubmissionResult($verdict, $matchedName);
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
	 * Attaches to each tile who submitted it, with one query for all of them.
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
		string            $name,
		int               $day,
		int               $month,
		string            $sourceUrl,
		SubmissionVerdict $verdict,
		?int              $candidateId,
		DateTimeImmutable $now
	): void
	{
		$this->entityManager->persist(new HolidayImportSubmission($agent, null, $name, $day, $month, $sourceUrl, $verdict, $candidateId, $now));
		$this->entityManager->flush();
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
	 * @param HolidayCandidate[] $candidates
	 * @return array<string, HolidayCandidate>
	 */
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
