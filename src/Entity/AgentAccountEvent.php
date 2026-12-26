<?php

namespace App\Entity;

use App\Enum\AgentAccountAction;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * One change to an agent account - who made it and when - so a token minted from a hijacked panel
 * session, or limits widened without asking, show up in the history (People → Agents).
 *
 * The actor is a name, not a foreign key: the history must outlive the admin account. Null means the
 * change came from the CLI (`app:agent:*`), which has no signed-in admin.
 */
#[ORM\Entity]
#[ORM\Table(name: 'agent_account_event')]
#[ORM\Index(name: 'idx_agent_event_created', columns: ['created_at'])]
#[ORM\Index(name: 'IDX_AGENT_EVENT_AGENT', columns: ['agent_account_id'])]
class AgentAccountEvent
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: 'integer')]
	private(set) int $id;

	#[ORM\ManyToOne(targetEntity: AgentAccount::class)]
	#[ORM\JoinColumn(name: 'agent_account_id', nullable: false)]
	private(set) AgentAccount $agent;

	#[ORM\Column(length: 16, enumType: AgentAccountAction::class)]
	private(set) AgentAccountAction $action;

	#[ORM\Column(length: 180, nullable: true)]
	private(set) ?string $actor;

	/** The limits (null meaning the default) after CREATED and LIMITS, the `llm` after CREATED and LLM. */
	#[ORM\Column(type: 'json', nullable: true)]
	private(set) ?array $details;

	#[ORM\Column(type: 'datetimetz_immutable')]
	private(set) DateTimeImmutable $createdAt;

	/**
	 * @param array<string, int|string|null>|null $details
	 */
	public function __construct(AgentAccount $agent, AgentAccountAction $action, ?string $actor, ?array $details, DateTimeImmutable $createdAt)
	{
		$this->agent = $agent;
		$this->action = $action;
		$this->actor = $actor;
		$this->details = $details;
		$this->createdAt = $createdAt;
	}
}
