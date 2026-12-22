<?php

namespace App\Ticket;

use App\Entity\Member;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Le membre connecté, tel que Doctrine peut l'enregistrer : sa session peut en garder une copie que l'EntityManager ne connaît plus.
 */
final readonly class TicketActor
{
    public function __construct(
        private Security $security,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function member(): Member
    {
        $user = $this->security->getUser();
        if (!$user instanceof Member || null === $user->getId()) {
            throw new \LogicException('Un membre connecté est nécessaire : l\'accès aux tickets est protégé par le pare-feu.');
        }

        return $this->entityManager->getReference(Member::class, $user->getId())
            ?? throw new \LogicException('Le membre connecté n\'existe plus en base.');
    }
}
