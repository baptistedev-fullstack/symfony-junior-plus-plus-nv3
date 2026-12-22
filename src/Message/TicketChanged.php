<?php

namespace App\Message;

use Symfony\Component\Uid\Uuid;

/**
 * Un ticket vient de changer d'état. Le message ne porte que l'identifiant de la ligne d'historique :
 * le handler relit tout en base, et le message ne contient ni adresse ni texte saisi.
 */
final readonly class TicketChanged
{
    public function __construct(public Uuid $eventId)
    {
    }
}
