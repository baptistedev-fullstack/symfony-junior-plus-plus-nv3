<?php

namespace App\Ticket;

use App\Entity\Ticket;
use Symfony\Component\Workflow\Attribute\AsWorkflow;
use Symfony\Component\Workflow\Attribute\Transition;
use Symfony\Component\Workflow\WorkflowTrait;

/**
 * Le parcours d'un ticket : seule référence des états de départ et d'arrivée.
 * Les droits ne sont pas ici mais dans TicketVoter, appelé par TicketGuard.
 * « announce » n'est pas diffusé : personne ne l'écoute.
 */
#[AsWorkflow(
    name: 'ticket',
    supports: Ticket::class,
    markingProperty: 'status',
    places: TicketStatus::class,
    eventsToDispatch: ['!workflow.announce'],
)]
final class TicketWorkflow
{
    use WorkflowTrait;

    #[Transition(TicketStatus::New, TicketStatus::Open)]
    public const string TAKE = 'take';

    #[Transition(TicketStatus::Open, TicketStatus::Waiting)]
    public const string ASK = 'ask';

    #[Transition(TicketStatus::Waiting, TicketStatus::Open)]
    public const string ANSWER = 'answer';

    #[Transition(TicketStatus::Waiting, TicketStatus::Open)]
    public const string RESUME = 'resume';

    #[Transition(TicketStatus::Open, TicketStatus::Resolved)]
    public const string RESOLVE = 'resolve';

    #[Transition(TicketStatus::Resolved, TicketStatus::Open)]
    public const string REOPEN = 'reopen';

    #[Transition(TicketStatus::Resolved, TicketStatus::Closed)]
    public const string CLOSE = 'close';

    #[Transition(TicketStatus::New, TicketStatus::Cancelled)]
    public const string CANCEL = 'cancel';

    /**
     * Le nom de chaque action dans l'historique et dans les emails. « answer » et « resume » ont les mêmes états de départ et
     * d'arrivée : sans ce nom, rien ne les distinguerait.
     */
    public const array LABELS = [
        self::TAKE => 'Prise en charge',
        self::ASK => 'Question',
        self::ANSWER => 'Réponse du demandeur',
        self::RESUME => 'Reprise sans réponse',
        self::RESOLVE => 'Résolution',
        self::REOPEN => 'Réouverture',
        self::CLOSE => 'Clôture',
        self::CANCEL => 'Annulation',
    ];
}
