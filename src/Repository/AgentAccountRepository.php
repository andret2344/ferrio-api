<?php

namespace App\Repository;

use App\Entity\AgentAccount;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AgentAccount>
 */
class AgentAccountRepository extends ServiceEntityRepository
{
	public function __construct(ManagerRegistry $registry)
	{
		parent::__construct($registry, AgentAccount::class);
	}

	public function findOneByName(string $name): ?AgentAccount
	{
		return $this->findOneBy(['name' => $name]);
	}

	public function findOneByTokenHash(string $tokenHash): ?AgentAccount
	{
		return $this->findOneBy(['tokenHash' => $tokenHash]);
	}
}
