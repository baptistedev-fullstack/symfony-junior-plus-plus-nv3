<?php

namespace App\Ticket;

/**
 * Un changement d'état refusé. getMessage() est écrit en français et peut être affiché tel quel à l'utilisateur.
 */
final class TransitionRefused extends \RuntimeException
{
}
