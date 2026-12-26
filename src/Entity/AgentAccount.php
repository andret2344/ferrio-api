<?php

namespace App\Entity;

use App\DTO\AgentLimits;
use App\Enum\AgentLlm;
use App\Repository\AgentAccountRepository;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Override;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * An AI agent allowed to propose holidays through `/agent/*`, and nothing else.
 *
 * Deliberately not an AdminUser with a smaller role: it has no password, so the panel's form login
 * cannot sign it in, and its role is fixed in code rather than read from a column, so no database
 * edit can ever grant it more. The token itself is never stored - only its SHA-256 (AgentToken).
 */
#[ORM\Entity(repositoryClass: AgentAccountRepository::class)]
#[ORM\Table(name: 'agent_account')]
class AgentAccount implements UserInterface
{
	public const string ROLE = 'ROLE_AGENT';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: 'integer')]
	private(set) int $id;

	#[ORM\Column(length: 64, unique: true)]
	private(set) string $name;

	#[ORM\Column(length: 64, unique: true)]
	private(set) string $tokenHash;

	/** Declared by the admin, for the icon only. */
	#[ORM\Column(length: 16, enumType: AgentLlm::class, options: ['default' => AgentLlm::OTHER->value])]
	private(set) AgentLlm $llm = AgentLlm::OTHER;

	/** Submissions allowed per AgentQuota::WINDOW; null means AgentQuota::DEFAULT_SUBMISSIONS. */
	#[ORM\Column(nullable: true)]
	private(set) ?int $submissionLimit = null;

	/** Unreviewed tiles allowed at once; null means AgentQuota::DEFAULT_PENDING. */
	#[ORM\Column(nullable: true)]
	private(set) ?int $pendingLimit = null;

	/** Accepted corrections per WINDOW; null means AgentQuota::DEFAULT_CORRECTIONS. */
	#[ORM\Column(nullable: true)]
	private(set) ?int $correctionLimit = null;

	/** Corrections with a change waiting at once; null means AgentQuota::DEFAULT_CORRECTIONS_PENDING. */
	#[ORM\Column(nullable: true)]
	private(set) ?int $correctionPendingLimit = null;

	public AgentLimits $limits {
		get => new AgentLimits($this->submissionLimit, $this->pendingLimit, $this->correctionLimit, $this->correctionPendingLimit);
	}

	#[ORM\Column(type: 'datetimetz_immutable')]
	private(set) DateTimeImmutable $createdAt;

	#[ORM\Column(type: 'datetimetz_immutable', nullable: true)]
	private(set) ?DateTimeImmutable $lastUsedAt = null;

	#[ORM\Column(type: 'datetimetz_immutable', nullable: true)]
	private(set) ?DateTimeImmutable $disabledAt = null;

	public bool $disabled {
		get => $this->disabledAt !== null;
	}

	public function __construct(string $name, string $tokenHash, DateTimeImmutable $createdAt)
	{
		$this->name = $name;
		$this->tokenHash = $tokenHash;
		$this->createdAt = $createdAt;
	}

	public function replaceToken(string $tokenHash): void
	{
		$this->tokenHash = $tokenHash;
	}

	public function disable(DateTimeImmutable $at): void
	{
		$this->disabledAt = $at;
	}

	public function enable(): void
	{
		$this->disabledAt = null;
	}

	public function setLlm(AgentLlm $llm): void
	{
		$this->llm = $llm;
	}

	public function setLimits(AgentLimits $limits): void
	{
		$this->submissionLimit = $limits->submissions;
		$this->pendingLimit = $limits->pending;
		$this->correctionLimit = $limits->corrections;
		$this->correctionPendingLimit = $limits->correctionsPending;
	}

	public function markUsed(DateTimeImmutable $at): void
	{
		$this->lastUsedAt = $at;
	}

	#[Override]
	public function getUserIdentifier(): string
	{
		return $this->name;
	}

	/**
	 * Fixed in code on purpose - see the class comment.
	 *
	 * @return string[]
	 */
	#[Override]
	public function getRoles(): array
	{
		return [self::ROLE];
	}
}
