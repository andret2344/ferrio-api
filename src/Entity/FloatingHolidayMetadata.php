<?php

namespace App\Entity;

use App\Enum\Algorithm;
use App\Repository\FloatingMetadataRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: FloatingMetadataRepository::class)]
class FloatingHolidayMetadata
{
	#[ORM\Id]
	#[ORM\Column(type: 'integer')]
	#[ORM\GeneratedValue]
	private(set) ?int $id;

	#[ORM\Column(type: 'boolean')]
	private(set) bool $usual;

	#[ORM\ManyToMany(targetEntity: Category::class, inversedBy: 'floatingHolidays')]
	#[ORM\JoinTable(name: 'floating_holiday_metadata_category')]
	#[ORM\JoinColumn(name: 'metadata_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
	#[ORM\InverseJoinColumn(name: 'category_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
	public Collection $categories;

	#[ORM\ManyToOne(targetEntity: Country::class)]
	#[ORM\JoinColumn(name: 'country_code', referencedColumnName: 'iso_code', nullable: true)]
	public ?Country $country;

	#[ORM\ManyToOne(targetEntity: Script::class)]
	#[ORM\JoinColumn(name: 'script_id', referencedColumnName: 'id')]
	public ?Script $script;

	#[ORM\Column(type: 'string')]
	private(set) string $args;

	/**
	 * The v3 args. An algorithm that takes none has an empty array; null is an old row never filled in.
	 *
	 * @var array<string, mixed>|null
	 */
	#[ORM\Column(type: 'json', nullable: true)]
	public ?array $algorithmArgs;

	#[ORM\OneToMany(targetEntity: FloatingHoliday::class, mappedBy: 'metadata', cascade: ['all'], orphanRemoval: true)]
	private(set) Collection $holidays;

	#[ORM\OneToMany(targetEntity: FloatingHolidayError::class, mappedBy: 'metadata', cascade: ['all'], orphanRemoval: true)]
	private(set) Collection $reports;

	#[ORM\Column(type: 'string', enumType: Algorithm::class)]
	public Algorithm $algorithm;

	#[ORM\Column(type: 'boolean')]
	public bool $matureContent;

	/**
	 * @param Category[] $categories
	 * @param array<string, mixed>|null $algorithmArgs
	 */
	public function __construct(
		bool      $usual,
		?Country  $country,
		array     $categories,
		?Script   $script,
		string    $args,
		bool      $matureContent,
		Algorithm $algorithm,
		?array    $algorithmArgs = null)
	{
		$this->usual = $usual;
		$this->country = $country;
		$this->categories = new ArrayCollection($categories);
		$this->script = $script;
		$this->args = $args;
		$this->holidays = new ArrayCollection();
		$this->reports = new ArrayCollection();
		$this->matureContent = $matureContent;
		$this->algorithm = $algorithm;
		$this->algorithmArgs = $algorithmArgs;
	}
}
