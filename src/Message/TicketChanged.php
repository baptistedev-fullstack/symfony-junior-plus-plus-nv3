<?php

namespace App\Message;

use Symfony\Component\Uid\Uuid;

/**
 * Un ticket vient de changer d'état : un email à envoyer à une personne. Un message par destinataire, pour qu'une nouvelle
 * tentative ne renvoie jamais l'email déjà parti à l'autre. Le message ne porte que deux identifiants :
 * le handler relit tout en base, et le message ne contient ni adresse ni texte saisi.
 */
final readonly class TicketChanged
{
    public function __construct(
        public Uuid $eventId,
        public int $recipientId,
    ) {
    }
}
