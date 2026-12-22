<?php

namespace App\Repository;

use App\Entity\Ticket;
use App\Entity\TicketEvent;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TicketEvent>
 */
class TicketEventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TicketEvent::class);
    }

    /**
     * L'historique d'un ticket, du plus ancien au plus récent.
     *
     * @return list<TicketEvent>
     */
    public function findHistory(Ticket $ticket): array
    {
        return $this->createQueryBuilder('e')
            // Chaque ligne affiche son auteur : on le lit avec elle, sans une requête par ligne.
            ->addSelect('actor')
            ->join('e.actor', 'actor')
            ->andWhere('e.ticket = :ticket')
            ->setParameter('ticket', $ticket)
            ->orderBy('e.occurredAt', 'ASC')
            // Un UUID v7 croît avec le temps : il départage deux lignes de la même seconde.
            ->addOrderBy('e.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
