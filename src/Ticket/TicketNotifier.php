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
 * Met les emails en file (un message par destinataire), dans la transaction du changement d'état : s'il est annulé, les messages le sont avec lui.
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
        foreach (self::recipientsOf($line) as $recipient) {
            $recipientId = $recipient->getId() ?? throw new \LogicException('Un destinataire sans identifiant : le membre n\'est pas enregistré.');
            $this->bus->dispatch(new TicketChanged($line->getId(), $recipientId));
        }
    }

    /**
     * Qui prévenir, dans cet ordre : le demandeur, puis l'agent du ticket.
     *  - prise, question, reprise sans réponse, résolution : le demandeur ;
     *  - réponse, réouverture : l'agent ;
     *  - clôture : l'agent, et le demandeur quand c'est un autre que lui qui clôt ;
     *  - annulation : personne.
     * Jamais l'auteur de l'action, jamais deux fois la même personne.
     * Le handler d'email s'en sert aussi : la règle n'existe qu'ici.
     *
     * @return list<Member>
     */
    public static function recipientsOf(TicketEvent $line): array
    {
        $ticket = $line->getTicket();
        $candidates = match ($line->getTransition()) {
            TicketWorkflow::TAKE, TicketWorkflow::ASK, TicketWorkflow::RESUME, TicketWorkflow::RESOLVE => [$ticket->getRequester()],
            TicketWorkflow::ANSWER, TicketWorkflow::REOPEN => [$ticket->getAgent()],
            TicketWorkflow::CLOSE => [$ticket->getRequester(), $ticket->getAgent()],
            default => [],
        };

        $recipients = [];
        foreach ($candidates as $candidate) {
            if (null === $candidate || $candidate->is($line->getActor())) {
                continue;
            }
            foreach ($recipients as $already) {
                if ($already->is($candidate)) {
                    continue 2;
                }
            }
            $recipients[] = $candidate;
        }

        return $recipients;
    }
}
