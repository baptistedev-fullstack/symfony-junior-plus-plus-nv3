<?php

namespace App\Tests\Ticket;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Workflow\Event\CompletedEvent;

/**
 * Service de test seulement (config/services.yaml, bloc when@test) : une panne à la demande,
 * pour prouver que le changement, l'historique et le message tiennent ensemble ou tombent ensemble.
 * Sans armement, il ne fait rien. Le conteneur est reconstruit à chaque test : rien ne passe d'un test au suivant.
 */
final class FailureSwitch
{
    public const string AFTER_THE_CHANGE = 'après le changement';
    public const string WHILE_QUEUEING = 'à la mise en file';
    public const string WHILE_QUEUEING_THE_SECOND = 'à la mise en file du second message';

    private ?string $armed = null;
    private int $queued = 0;

    public function arm(string $when): void
    {
        $this->armed = $when;
    }

    /** Après TicketHistory et TicketNotifier : tout est déjà écrit en mémoire et mis en file. */
    #[AsEventListener(event: 'workflow.ticket.completed', priority: -100)]
    public function afterTheChange(CompletedEvent $event): void
    {
        $this->failIf(self::AFTER_THE_CHANGE);
    }

    #[AsEventListener]
    public function whileQueueing(SendMessageToTransportsEvent $event): void
    {
        $this->failIf(self::WHILE_QUEUEING);
        if (2 === ++$this->queued) {
            $this->failIf(self::WHILE_QUEUEING_THE_SECOND);
        }
    }

    private function failIf(string $when): void
    {
        if ($when === $this->armed) {
            throw new \RuntimeException('Panne simulée '.$when.'.');
        }
    }
}
