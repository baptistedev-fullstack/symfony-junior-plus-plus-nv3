<?php

namespace App\Ticket;

use Symfony\Component\Workflow\Attribute\Place;

/**
 * Les six états d'un ticket. La description de chaque #[Place] est le libellé affiché : label() la relit.
 */
enum TicketStatus: string
{
    #[Place(description: 'Nouveau')]
    case New = 'new';

    #[Place(description: 'En cours')]
    case Open = 'open';

    #[Place(description: 'En attente')]
    case Waiting = 'waiting';

    #[Place(description: 'Résolu')]
    case Resolved = 'resolved';

    #[Place(description: 'Clos')]
    case Closed = 'closed';

    #[Place(description: 'Annulé')]
    case Cancelled = 'cancelled';

    public function label(): string
    {
        $place = new \ReflectionEnumBackedCase(self::class, $this->name)->getAttributes(Place::class)[0]->newInstance();

        return $place->metadata['description'];
    }
}
