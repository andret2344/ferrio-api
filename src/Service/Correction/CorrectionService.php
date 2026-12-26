<?php

namespace App\Service\Correction;

use App\DTO\AgentCorrection;
use App\DTO\ProposedChange;
use App\Entity\AgentAccount;
use App\Entity\Category;
use App\Entity\Country;
use App\Entity\FixedHoliday;
use App\Entity\FixedHolidayMetadata;
use App\Entity\FloatingHoliday;
use App\Entity\FloatingHolidayMetadata;
use App\Entity\HolidayCorrection;
use App\Entity\HolidayCorrectionItem;
use App\Entity\Language;
use App\Enum\Algorithm;
use App\Enum\CorrectionDecision;
use App\Enum\CorrectionField;
use App\Enum\CorrectionItemStatus;
use App\Enum\CorrectionStatus;
use App\Enum\CorrectionVerdict;
use App\Enum\HolidayKind;
use App\Service\AlgorithmResolver;
use App\Service\HolidayRemover;
use App\Service\Import\HolidayImportService;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Throwable;

/**
 * Agents' corrections of stored holidays, start to end: filing one (`submit`), the admin's decision on
 * each change (`accept`, `reject`) and where everything stands - all computed from the decisions, the
 * correction and the holiday as it is now, never stored.
 *
 * Accepting a change is the admin's act, never the agent's: nothing here writes to a holiday except
 * `accept`. It always writes, also when the holiday changed since the agent saw it (`isStale`); the
 * panel shows that before the admin clicks, and the agent sees the change marked stale.
 */
class CorrectionService
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly HolidayState           $state,
		private readonly AlgorithmResolver      $resolver,
		private readonly HolidayRemover         $remover,
		private readonly HolidayImportService   $importService,
	)
	{
	}

	/**
	 * Files the correction, or records that it filed nothing. Limits are the caller's (AgentQuota).
	 *
	 * @throws CorrectionException 404 for an unknown holiday, 422 for a value Ferrio does not know
	 */
	public function submit(AgentAccount $agent, AgentCorrection $request, DateTimeImmutable $now): CorrectionResult
	{
		$metadata = $this->state->find($request->kind, $request->holidayId);
		if ($metadata === null) {
			throw CorrectionException::notFound(sprintf('No %s holiday has id %d; look it up in GET /v3/holidays.', $request->kind, $request->holidayId));
		}
		$this->checkKnown($metadata, $request->changes);

		$kept = [];
		$dropped = [];
		foreach ($request->changes as $change) {
			$before = HolidayState::value($metadata, $change->field, $change->languageCode);
			$why = null;
			if ($change->field !== CorrectionField::DELETE && HolidayState::same($before, $change->after)) {
				$why = CorrectionResult::UNCHANGED;
			} else if ($this->rejectedBefore($request->kind, $request->holidayId, $change)) {
				$why = CorrectionResult::REJECTED_BEFORE;
			}
			if ($why !== null) {
				$dropped[] = ['field' => $change->field->value, 'language' => $change->languageCode, 'why' => $why];
				continue;
			}
			$kept[] = [$change, $before];
		}

		$earlier = [];
		if ($kept !== []) {
			$earlier = $this->replaceable($agent, $request->kind, $request->holidayId);
		}
		$verdict = CorrectionVerdict::CREATED;
		if ($kept === []) {
			$verdict = CorrectionVerdict::NOOP;
			if (in_array(CorrectionResult::REJECTED_BEFORE, array_column($dropped, 'why'), true)) {
				$verdict = CorrectionVerdict::REJECTED;
			}
		} else if ($earlier !== []) {
			$verdict = CorrectionVerdict::REPLACED;
		}

		$correction = new HolidayCorrection(
			$agent,
			$request->kind,
			$request->holidayId,
			HolidayState::polishName($metadata),
			$request->sourceUrl,
			$request->reason,
			$verdict,
			$now
		);
		foreach ($kept as [$change, $before]) {
			$correction->addItem(new HolidayCorrectionItem($correction, $change->field, $change->languageCode, $before, HolidayState::normalize($change->after)));
		}
		$this->entityManager->persist($correction);
		$this->entityManager->flush();

		$replacedId = null;
		foreach ($earlier as $old) {
			$old->replaceBy($correction, $now);
			$replacedId = $old->id;
		}
		if ($earlier !== []) {
			$this->entityManager->flush();
		}
		return new CorrectionResult($correction, $dropped, $replacedId);
	}

	/**
	 * Writes the proposed value into the holiday and records the decision.
	 *
	 * @throws CorrectionException 409 when the change is not pending or cannot be applied as it stands
	 */
	public function accept(HolidayCorrectionItem $item, string $admin, DateTimeImmutable $now): void
	{
		$correction = $item->correction;
		$metadata = $this->state->find($correction->kind, $correction->metadataId);
		if ($this->itemStatus($item, $metadata !== null) !== CorrectionItemStatus::PENDING) {
			throw CorrectionException::conflict('This change is no longer waiting for a decision.');
		}
		if ($item->field === CorrectionField::DELETE) {
			$item->decide(CorrectionDecision::ACCEPTED, $admin, null, $now);
			$this->entityManager->flush();
			$this->remover->remove($metadata);
			return;
		}
		if ($item->field === CorrectionField::COUNTRY
			|| ($item->field === CorrectionField::NAME && $item->languageCode === Language::DEFAULT_CODE)) {
			$this->importService->keepSettled(HolidayKind::from($correction->kind), $correction->metadataId);
		}
		$this->apply($metadata, $item);
		$item->decide(CorrectionDecision::ACCEPTED, $admin, null, $now);
		$this->entityManager->flush();
	}

	/**
	 * @throws CorrectionException 409 when the change is not pending
	 */
	public function reject(HolidayCorrectionItem $item, string $admin, ?string $reason, DateTimeImmutable $now): void
	{
		$correction = $item->correction;
		$exists = $this->state->find($correction->kind, $correction->metadataId) !== null;
		if ($this->itemStatus($item, $exists) !== CorrectionItemStatus::PENDING) {
			throw CorrectionException::conflict('This change is no longer waiting for a decision.');
		}
		if ($reason !== null && trim($reason) === '') {
			$reason = null;
		}
		$item->decide(CorrectionDecision::REJECTED, $admin, $reason, $now);
		$this->entityManager->flush();
	}

	public function itemStatus(HolidayCorrectionItem $item, bool $holidayExists): CorrectionItemStatus
	{
		return self::statusOf($item->decision, $item->correction->replacedAt !== null, $holidayExists);
	}

	private static function statusOf(?CorrectionDecision $decision, bool $replaced, bool $holidayExists): CorrectionItemStatus
	{
		if ($decision === CorrectionDecision::ACCEPTED) {
			return CorrectionItemStatus::ACCEPTED;
		}
		if ($decision === CorrectionDecision::REJECTED) {
			return CorrectionItemStatus::REJECTED;
		}
		if ($replaced) {
			return CorrectionItemStatus::REPLACED;
		}
		if (!$holidayExists) {
			return CorrectionItemStatus::HOLIDAY_DELETED;
		}
		return CorrectionItemStatus::PENDING;
	}

	/**
	 * A pending change whose field no longer holds the value it had when the correction arrived.
	 */
	public function isStale(HolidayCorrectionItem $item, FixedHolidayMetadata|FloatingHolidayMetadata|null $metadata): bool
	{
		if ($metadata === null || $item->field === CorrectionField::DELETE) {
			return false;
		}
		return !HolidayState::same($item->before, HolidayState::value($metadata, $item->field, $item->languageCode));
	}

	public function status(HolidayCorrection $correction, bool $holidayExists): CorrectionStatus
	{
		$items = array_map(fn(HolidayCorrectionItem $item) => $this->itemStatus($item, $holidayExists), $correction->items->toArray());
		return CorrectionStatus::of($correction->verdict, array_values($items));
	}

	/**
	 * The status of every filed correction that passes the filters, by id, newest first. Reads plain
	 * columns, not entities, so it covers the whole history without a limit.
	 *
	 * @return array<int, CorrectionStatus>
	 */
	public function statuses(string $agentName = '', ?CorrectionField $field = null, ?int $id = null): array
	{
		$builder = $this->entityManager->createQueryBuilder()
			->select('c.id', 'c.verdict', 'c.replacedAt', 'i.decision', 'fixed.id AS fixedId', 'floating.id AS floatingId')
			->from(HolidayCorrection::class, 'c')
			->join('c.agent', 'a')
			->join('c.items', 'i')
			->leftJoin(FixedHolidayMetadata::class, 'fixed', 'WITH', 'c.kind = :fixed AND fixed.id = c.metadataId')
			->leftJoin(FloatingHolidayMetadata::class, 'floating', 'WITH', 'c.kind = :floating AND floating.id = c.metadataId')
			->where('c.verdict IN (:filed)')
			->setParameter('fixed', HolidayKind::FIXED->value)
			->setParameter('floating', HolidayKind::FLOATING->value)
			->setParameter('filed', [CorrectionVerdict::CREATED->value, CorrectionVerdict::REPLACED->value])
			->orderBy('c.createdAt', 'DESC')
			->addOrderBy('c.id', 'DESC');
		if ($id !== null) {
			$builder->andWhere('c.id = :id')->setParameter('id', $id);
		}
		if ($agentName !== '') {
			$builder->andWhere('a.name = :agent')->setParameter('agent', $agentName);
		}
		if ($field !== null) {
			$builder->andWhere('EXISTS (SELECT f.id FROM ' . HolidayCorrectionItem::class . ' f WHERE f.correction = c AND f.field = :field)')
				->setParameter('field', $field->value);
		}
		$verdicts = [];
		$items = [];
		foreach ($builder->getQuery()->getArrayResult() as $row) {
			$exists = $row['fixedId'] !== null || $row['floatingId'] !== null;
			$verdicts[$row['id']] = $row['verdict'];
			$items[$row['id']][] = self::statusOf($row['decision'], $row['replacedAt'] !== null, $exists);
		}
		$statuses = [];
		foreach ($items as $correctionId => $itemStatuses) {
			$statuses[$correctionId] = CorrectionStatus::of($verdicts[$correctionId], $itemStatuses);
		}
		return $statuses;
	}

	/**
	 * Which of the corrections' holidays still exist, keyed "kind:id".
	 *
	 * @param iterable<HolidayCorrection> $corrections
	 * @return array<string, FixedHolidayMetadata|FloatingHolidayMetadata>
	 */
	public function holidays(iterable $corrections): array
	{
		$ids = ['fixed' => [], 'floating' => []];
		foreach ($corrections as $correction) {
			$ids[$correction->kind][$correction->metadataId] = $correction->metadataId;
		}
		$found = [];
		foreach (HolidayKind::cases() as $kind) {
			if ($ids[$kind->value] === []) {
				continue;
			}
			foreach ($this->entityManager->getRepository($kind->metadataClass())->findBy(['id' => array_values($ids[$kind->value])]) as $metadata) {
				$found[$kind->value . ':' . $metadata->id] = $metadata;
			}
		}
		return $found;
	}

	/**
	 * The agent's corrections with a change still waiting - what its pending limit counts.
	 */
	public function pendingCount(AgentAccount $agent): int
	{
		return count($this->waiting($agent));
	}

	/**
	 * Corrections with a change waiting for the admin, oldest first; for one agent or for all.
	 *
	 * @return list<HolidayCorrection>
	 */
	public function waiting(?AgentAccount $agent = null): array
	{
		$builder = $this->entityManager->createQueryBuilder()
			->select('c')
			->from(HolidayCorrection::class, 'c')
			->where('c.replacedAt IS NULL')
			->andWhere('c.verdict IN (:filed)')
			->andWhere('EXISTS (SELECT i.id FROM ' . HolidayCorrectionItem::class . ' i WHERE i.correction = c AND i.decision IS NULL)')
			->setParameter('filed', [CorrectionVerdict::CREATED->value, CorrectionVerdict::REPLACED->value])
			->orderBy('c.createdAt', 'ASC')
			->addOrderBy('c.id', 'ASC');
		if ($agent !== null) {
			$builder->andWhere('c.agent = :agent')->setParameter('agent', $agent);
		}
		/** @var list<HolidayCorrection> $candidates */
		$candidates = $builder->getQuery()->getResult();
		$holidays = $this->holidays($candidates);
		return array_values(array_filter(
			$candidates,
			fn(HolidayCorrection $correction) => isset($holidays[$correction->kind . ':' . $correction->metadataId])
		));
	}

	/**
	 * Waiting corrections of one holiday, for the marker on its detail page.
	 */
	public function waitingFor(string $kind, int $metadataId): int
	{
		return (int)$this->entityManager->createQueryBuilder()
			->select('COUNT(c.id)')
			->from(HolidayCorrection::class, 'c')
			->where('c.kind = :kind AND c.metadataId = :id')
			->andWhere('c.replacedAt IS NULL')
			->andWhere('EXISTS (SELECT i.id FROM ' . HolidayCorrectionItem::class . ' i WHERE i.correction = c AND i.decision IS NULL)')
			->setParameter('kind', $kind)
			->setParameter('id', $metadataId)
			->getQuery()
			->getSingleScalarResult();
	}

	/**
	 * @param list<ProposedChange> $changes
	 * @throws CorrectionException 422
	 */
	private function checkKnown(FixedHolidayMetadata|FloatingHolidayMetadata $metadata, array $changes): void
	{
		$named = [];
		foreach ($changes as $change) {
			if ($change->field === CorrectionField::NAME) {
				$named[$change->languageCode] = true;
			}
		}
		foreach ($changes as $change) {
			$label = 'changes.' . $change->field->value;
			if ($change->field->perLanguage()) {
				$code = (string)$change->languageCode;
				// The request's keys are plural: names, descriptions, urls.
				$label = sprintf('changes.%ss.%s', $change->field->value, $code);
				if ($this->entityManager->getRepository(Language::class)->find($code) === null) {
					throw CorrectionException::invalid(sprintf('%s: "%s" is not a language in GET /agent/vocabulary.', $label, $code));
				}
				// A new translation starts with its name; a description or URL alone has nowhere to go.
				if ($change->field !== CorrectionField::NAME && HolidayState::row($metadata, $code) === null && !isset($named[$code])) {
					throw CorrectionException::invalid(sprintf('%s: the holiday has no "%s" translation; propose its name in changes.names too.', $label, $code));
				}
			}
			if ($change->field === CorrectionField::COUNTRY && $change->after !== null
				&& $this->entityManager->getRepository(Country::class)->find($change->after) === null) {
				throw CorrectionException::invalid(sprintf('changes.country: "%s" is not in GET /agent/vocabulary.', $change->after));
			}
			if ($change->field === CorrectionField::TAGS) {
				$known = array_map(fn(Category $tag) => $tag->slug, $this->entityManager->getRepository(Category::class)->findBy(['slug' => $change->after]));
				$unknown = array_diff($change->after, $known);
				if ($unknown !== []) {
					throw CorrectionException::invalid(sprintf('changes.tags: not in GET /agent/vocabulary: %s. Ask for a missing tag in "reason" instead.', implode(', ', $unknown)));
				}
			}
			if ($change->field === CorrectionField::ALGORITHM && !$this->givesDates($change->after)) {
				throw CorrectionException::invalid('changes.algorithm: these args give no date this year or next; check them against the algorithm.');
			}
		}
	}

	/**
	 * @param array{algorithm: string, args: array<string, mixed>} $value
	 */
	private function givesDates(array $value): bool
	{
		$year = (int)(new DateTimeImmutable())->format('Y');
		foreach ([$year, $year + 1] as $candidate) {
			try {
				if ($this->resolver->resolve(Algorithm::from($value['algorithm']), $value['args'], $candidate) !== null) {
					return true;
				}
			} catch (Throwable) {
				// Malformed args are the same answer as no date.
			}
		}
		return false;
	}

	/**
	 * Whether the admin already rejected this value of this field of this holiday, from any agent.
	 */
	private function rejectedBefore(string $kind, int $metadataId, ProposedChange $change): bool
	{
		$builder = $this->entityManager->createQueryBuilder()
			->select('i')
			->from(HolidayCorrectionItem::class, 'i')
			->join('i.correction', 'c')
			->where('c.kind = :kind AND c.metadataId = :id')
			->andWhere('i.field = :field AND i.decision = :rejected')
			->setParameter('kind', $kind)
			->setParameter('id', $metadataId)
			->setParameter('field', $change->field->value)
			->setParameter('rejected', CorrectionDecision::REJECTED->value);
		if ($change->languageCode === null) {
			$builder->andWhere('i.languageCode IS NULL');
		} else {
			$builder->andWhere('i.languageCode = :language')->setParameter('language', $change->languageCode);
		}
		foreach ($builder->getQuery()->getResult() as $item) {
			if (HolidayState::same($item->after, $change->after)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * This agent's earlier corrections of the holiday that still have a change waiting.
	 *
	 * @return list<HolidayCorrection>
	 */
	private function replaceable(AgentAccount $agent, string $kind, int $metadataId): array
	{
		return $this->entityManager->createQueryBuilder()
			->select('c')
			->from(HolidayCorrection::class, 'c')
			->where('c.agent = :agent AND c.kind = :kind AND c.metadataId = :id')
			->andWhere('c.replacedAt IS NULL')
			->andWhere('EXISTS (SELECT i.id FROM ' . HolidayCorrectionItem::class . ' i WHERE i.correction = c AND i.decision IS NULL)')
			->setParameter('agent', $agent)
			->setParameter('kind', $kind)
			->setParameter('id', $metadataId)
			->orderBy('c.id', 'ASC')
			->getQuery()
			->getResult();
	}

	/**
	 * @throws CorrectionException 409
	 */
	private function apply(FixedHolidayMetadata|FloatingHolidayMetadata $metadata, HolidayCorrectionItem $item): void
	{
		$after = $item->after;
		switch ($item->field) {
			case CorrectionField::NAME:
				$row = HolidayState::row($metadata, (string)$item->languageCode);
				if ($row === null) {
					$language = $this->entityManager->getRepository(Language::class)->find((string)$item->languageCode);
					if ($language === null) {
						throw CorrectionException::conflict(sprintf('The language "%s" no longer exists.', $item->languageCode));
					}
					if ($metadata instanceof FixedHolidayMetadata) {
						$row = new FixedHoliday($language, $metadata, (string)$after, null, '');
					} else {
						$row = new FloatingHoliday($language, $metadata, (string)$after, null, '');
					}
					// A brand-new translation is the agent's text: the flag says so.
					$row->aiGenerated = true;
					$metadata->holidays->add($row);
					$this->entityManager->persist($row);
					return;
				}
				$row->name = (string)$after;
				return;
			case CorrectionField::DESCRIPTION:
				$row = $this->existingRow($metadata, $item);
				$row->description = (string)$after;
				$row->aiGenerated = true;
				return;
			case CorrectionField::URL:
				$this->existingRow($metadata, $item)->url = (string)$after;
				return;
			case CorrectionField::DATE:
				/** @var FixedHolidayMetadata $metadata */
				$metadata->day = (int)$after['day'];
				$metadata->month = (int)$after['month'];
				return;
			case CorrectionField::ALGORITHM:
				/** @var FloatingHolidayMetadata $metadata */
				$metadata->algorithm = Algorithm::from($after['algorithm']);
				$metadata->algorithmArgs = (string)json_encode($after['args'], JSON_UNESCAPED_UNICODE);
				return;
			case CorrectionField::COUNTRY:
				$country = null;
				if ($after !== null) {
					$country = $this->entityManager->getRepository(Country::class)->find($after);
					if ($country === null) {
						throw CorrectionException::conflict(sprintf('The country "%s" no longer exists.', $after));
					}
				}
				$metadata->country = $country;
				return;
			case CorrectionField::TAGS:
				$tags = $this->entityManager->getRepository(Category::class)->findBy(['slug' => $after]);
				if (count($tags) !== count($after)) {
					throw CorrectionException::conflict('A proposed tag no longer exists.');
				}
				$metadata->categories = new ArrayCollection($tags);
				return;
			case CorrectionField::MATURE:
				$metadata->matureContent = (bool)$after;
				return;
			case CorrectionField::DELETE:
				return;
		}
	}

	private function existingRow(FixedHolidayMetadata|FloatingHolidayMetadata $metadata, HolidayCorrectionItem $item): FixedHoliday|FloatingHoliday
	{
		$row = HolidayState::row($metadata, (string)$item->languageCode);
		if ($row === null) {
			throw CorrectionException::conflict(sprintf('The holiday has no "%s" translation yet: accept its name first.', $item->languageCode));
		}
		return $row;
	}
}
