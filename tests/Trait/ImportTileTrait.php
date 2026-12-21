<?php

namespace App\Tests\Trait;

use App\Entity\HolidayImportCandidate;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A tile on the import page without going through an agent: no submission, so no country.
 */
trait ImportTileTrait
{
	private static function createTile(EntityManagerInterface $entityManager, string $name, int $day, int $month): HolidayImportCandidate
	{
		$tile = new HolidayImportCandidate($name, new DateTimeImmutable());
		$tile->addDate($day, $month);
		$entityManager->persist($tile);
		$entityManager->flush();
		return $tile;
	}
}
