<?php

namespace App\Service;

use App\Entity\FixedHolidayMetadata;
use App\Entity\FixedHolidaySuggestion;
use App\Entity\FloatingHolidayMetadata;
use App\Entity\FloatingHolidaySuggestion;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Deletes a stored holiday: the detail page's Delete and an accepted "delete" correction. Translations,
 * error reports and tag rows cascade; user suggestions pointing at it are unlinked first, so their
 * history survives. Agent corrections refer to it by a plain id and are not touched.
 */
class HolidayRemover
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
	)
	{
	}

	public function remove(FixedHolidayMetadata|FloatingHolidayMetadata $metadata): void
	{
		$suggestionClass = FloatingHolidaySuggestion::class;
		if ($metadata instanceof FixedHolidayMetadata) {
			$suggestionClass = FixedHolidaySuggestion::class;
		}
		$this->entityManager->wrapInTransaction(function () use ($metadata, $suggestionClass): void {
			$this->entityManager->createQueryBuilder()
				->update($suggestionClass, 's')
				->set('s.holiday', ':null')
				->where('s.holiday = :id')
				->setParameter('null', null)
				->setParameter('id', $metadata->id)
				->getQuery()
				->execute();
			$this->entityManager->remove($metadata);
		});
	}
}
