<?php

namespace App\Ticket;

use App\Entity\Member;
use App\Entity\Ticket;
use App\Security\Voter\TicketVoter;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Workflow\Attribute\AsGuardListener;
use Symfony\Component\Workflow\Event\GuardEvent;
use Symfony\Component\Workflow\TransitionBlocker;

/**
 * Garde de toutes les transitions du ticket : une seule raison de refus, jamais deux.
 * Le propre ticket passe d'abord, puis les droits du voter.
 */
#[AsGuardListener('ticket')]
final readonly class TicketGuard
{
    public const string OWN_TICKET = 'own_ticket';
    public const string DENIED = 'denied';

    /** Personne ne prend, ne questionne, ne reprend ni ne résout son propre ticket, responsable compris. */
    private const array NOT_ON_OWN_TICKET = [TicketWorkflow::TAKE, TicketWorkflow::ASK, TicketWorkflow::RESUME, TicketWorkflow::RESOLVE];

    public function __construct(private Security $security)
    {
    }

    public function __invoke(GuardEvent $event): void
    {
        $ticket = $event->getSubject();
        \assert($ticket instanceof Ticket);
        $transition = $event->getTransition()->getName();

        $user = $this->security->getUser();
        if ($user instanceof Member && $ticket->getRequester()->is($user) && \in_array($transition, self::NOT_ON_OWN_TICKET, true)) {
            $event->addTransitionBlocker(new TransitionBlocker('Vous ne pouvez pas traiter votre propre demande.', self::OWN_TICKET));

            return;
        }

        $decision = new AccessDecision();
        if (!$this->security->isGranted(TicketVoter::PREFIX.$transition, $ticket, $decision)) {
            $reasons = array_merge(...array_map(static fn ($vote) => $vote->reasons, $decision->votes));
            $event->addTransitionBlocker(new TransitionBlocker($reasons[0] ?? $decision->getMessage(), self::DENIED));
        }
    }
}
