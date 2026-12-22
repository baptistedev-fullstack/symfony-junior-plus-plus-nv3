<?php

namespace App\Ticket;

use App\Entity\Ticket;
use App\Entity\TicketEvent;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Workflow\Attribute\AsCompletedListener;
use Symfony\Component\Workflow\Event\CompletedEvent;

/**
 * Écrit une ligne d'historique à chaque changement d'état, dans la même transaction que le changement.
 *
 * La ligne créée est gardée, le temps du changement, pour TicketNotifier : le message d'email porte son identifiant.
 * Elle est rangée dans un WeakMap indexé par le ticket et non dans une propriété : le worker et FrankenPHP
 * réutilisent le service d'un changement au suivant, et une propriété garderait la ligne du précédent.
 */
#[AsCompletedListener(workflow: 'ticket')]
final class TicketHistory
{
    /** @var \WeakMap<Ticket, TicketEvent> */
    private \WeakMap $written;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TicketActor $actor,
        private readonly ClockInterface $clock,
    ) {
        $this->written = new \WeakMap();
    }

    public function __invoke(CompletedEvent $event): void
    {
        $ticket = $event->getSubject();
        \assert($ticket instanceof Ticket);
        $transition = $event->getTransition() ?? throw new \LogicException('Un changement d\'état sans transition.');

        $line = new TicketEvent(
            $ticket,
            $this->actor->member(),
            $transition->getName(),
            TicketStatus::from($transition->getFroms()[0]),
            $ticket->getStatus(),
            \is_string($comment = $event->getContext()['comment'] ?? null) ? $comment : null,
            $this->clock->now(),
        );
        $this->entityManager->persist($line);
        $this->written[$ticket] = $line;
    }

    /**
     * La ligne écrite pour ce ticket, une seule fois : la reprendre l'oublie, pour qu'un changement suivant ne retrouve jamais celle-ci.
     *
     * @throws \LogicException si aucune ligne n'a été écrite : la notification passerait avant l'historique
     */
    public function pull(Ticket $ticket): TicketEvent
    {
        $line = $this->written[$ticket] ?? throw new \LogicException('Aucune ligne d\'historique écrite pour ce ticket : TicketNotifier doit passer après TicketHistory.');
        unset($this->written[$ticket]);

        return $line;
    }
}
