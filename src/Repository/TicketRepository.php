<?php

namespace App\Repository;

use App\Entity\Member;
use App\Entity\Ticket;
use App\Ticket\TicketStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * @extends ServiceEntityRepository<Ticket>
 */
class TicketRepository extends ServiceEntityRepository
{
    public const int PER_PAGE = 20;

    public function __construct(ManagerRegistry $registry, private readonly RoleHierarchyInterface $roleHierarchy)
    {
        parent::__construct($registry, Ticket::class);
    }

    /**
     * Les tickets que le membre a le droit de voir, du plus récent au plus ancien, vingt par page.
     *
     * @return Paginator<Ticket>
     */
    public function findVisibleTo(Member $member, ?TicketStatus $status, int $page): Paginator
    {
        $query = $this->visibleTo($member)
            // Les demandeurs et les agents s'affichent dans la liste : on les lit avec elle, sans une requête par ligne.
            ->addSelect('requester', 'agent')
            ->join('t.requester', 'requester')
            ->leftJoin('t.agent', 'agent')
            ->orderBy('t.createdAt', 'DESC')
            ->addOrderBy('t.id', 'DESC')
            ->setFirstResult((max(1, $page) - 1) * self::PER_PAGE)
            ->setMaxResults(self::PER_PAGE);

        if (null !== $status) {
            $query->andWhere('t.status = :status')->setParameter('status', $status);
        }

        // Aucune collection n'est jointe : les lignes ne se multiplient pas, la requête de comptage reste simple.
        return new Paginator($query, fetchJoinCollection: false);
    }

    /**
     * Le ticket, ou null s'il n'existe pas ou n'est pas à la portée du membre : on ne distingue pas les deux cas.
     */
    public function findOneVisibleTo(int $id, Member $member): ?Ticket
    {
        return $this->visibleTo($member)
            ->andWhere('t.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();
    }

    private function visibleTo(Member $member): QueryBuilder
    {
        $query = $this->createQueryBuilder('t');

        $reachable = $this->roleHierarchy->getReachableRoleNames($member->getRoles());
        if (!\in_array(Member::ROLE_AGENT, $reachable, true)) {
            $query->andWhere('t.requester = :member')->setParameter('member', $member);
        }

        return $query;
    }
}
