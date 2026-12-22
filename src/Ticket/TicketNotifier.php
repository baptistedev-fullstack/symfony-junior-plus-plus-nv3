<?php

namespace App\Ticket;

use App\Entity\Member;
use App\Entity\Ticket;
use App\Entity\TicketEvent;
use App\Message\TicketChanged;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\Attribute\AsCompletedListener;
use Symfony\Component\Workflow\Event\CompletedEvent;

/**
 * Met l'email en file, dans la transaction du changement d'état : s'il est annulé, le message l'est avec lui.
 * Passe après TicketHistory, dont il a besoin de la ligne.
 */
#[AsCompletedListener(workflow: 'ticket', after: TicketHistory::class)]
final readonly class TicketNotifier
{
    public function __construct(
        private TicketHistory $history,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(CompletedEvent $event): void
    {
        $ticket = $event->getSubject();
        \assert($ticket instanceof Ticket);

        $line = $this->history->pull($ticket);
        if ($line->getTransition() !== $event->getTransition()?->getName()) {
            throw new \LogicException('La ligne d\'historique ne correspond pas à ce changement d\'état.');
        }
        if (null === self::recipientOf($line)) {
            return;
        }

        $this->bus->dispatch(new TicketChanged($line->getId()));
    }

    /**
     * Qui prévenir : le demandeur quand un agent agit (prise, question, résolution), l'agent du ticket pour une réponse, une
     * réouverture ou une clôture (même quand un responsable clôt : le demandeur n'est alors pas prévenu), personne pour
     * une annulation. Jamais l'auteur de l'action.
     * Le handler d'email s'en sert aussi : la règle n'existe qu'ici.
     */
    public static function recipientOf(TicketEvent $line): ?Member
    {
        $ticket = $line->getTicket();
        $recipient = match ($line->getTransition()) {
            TicketWorkflow::TAKE, TicketWorkflow::ASK, TicketWorkflow::RESOLVE => $ticket->getRequester(),
            TicketWorkflow::ANSWER, TicketWorkflow::REOPEN, TicketWorkflow::CLOSE => $ticket->getAgent(),
            default => null,
        };

        return null === $recipient || $recipient->is($line->getActor()) ? null : $recipient;
    }
}
