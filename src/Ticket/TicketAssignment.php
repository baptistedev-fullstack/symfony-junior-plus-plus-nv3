<?php

namespace App\Ticket;

use App\Entity\Ticket;
use Symfony\Component\Workflow\Attribute\AsTransitionListener;
use Symfony\Component\Workflow\Event\TransitionEvent;

/**
 * Celui qui prend le ticket en devient l'agent. Dans la transaction du changement d'état, comme tous les écouteurs.
 */
#[AsTransitionListener(workflow: 'ticket', transition: TicketWorkflow::TAKE)]
final readonly class TicketAssignment
{
    public function __construct(private TicketActor $actor)
    {
    }

    public function __invoke(TransitionEvent $event): void
    {
        $ticket = $event->getSubject();
        \assert($ticket instanceof Ticket);

        $ticket->assignTo($this->actor->member());
    }
}
