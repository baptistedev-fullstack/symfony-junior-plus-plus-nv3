<?php

namespace App\Tests\Ticket;

use App\Message\TicketChanged;
use App\Ticket\TicketAssignment;
use App\Ticket\TicketHistory;
use App\Ticket\TicketNotifier;
use App\Ticket\TicketWorkflow;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Workflow\Attribute\AsCompletedListener;

class ListenerOrderTest extends DeskTestCase
{
    public function testHistoryIsWrittenBeforeTheNotification(): void
    {
        $order = $this->listenerClasses('workflow.ticket.completed');

        $history = array_search(TicketHistory::class, $order, true);
        $notifier = array_search(TicketNotifier::class, $order, true);
        $this->assertIsInt($history, 'TicketHistory écoute « completed ».');
        $this->assertIsInt($notifier, 'TicketNotifier écoute « completed ».');
        $this->assertLessThan($notifier, $history);
    }

    public function testTheNotifierDeclaresThatItComesAfterTheHistory(): void
    {
        // Deux écouteurs de même priorité passent dans l'ordre d'enregistrement : l'ordre ci-dessus peut être bon par chance.
        // La déclaration « after » est ce qui le garantit, et c'est elle que ce test lit.
        $attributes = (new \ReflectionClass(TicketNotifier::class))->getAttributes(AsCompletedListener::class);

        $this->assertCount(1, $attributes);
        $this->assertSame(TicketHistory::class, $attributes[0]->newInstance()->after);
    }

    public function testTheAssignmentListensToTakeOnly(): void
    {
        $this->assertContains(TicketAssignment::class, $this->listenerClasses('workflow.ticket.transition.take'));
        $this->assertNotContains(TicketAssignment::class, $this->listenerClasses('workflow.ticket.transition'));
        $this->assertNotContains(TicketAssignment::class, $this->listenerClasses('workflow.ticket.transition.resolve'));
    }

    public function testTheNotificationPointsAtTheLineWrittenJustBefore(): void
    {
        $ticket = $this->ticket('alice@example.com');
        $this->logIn('chloe@example.com');

        $this->desk->apply($ticket, TicketWorkflow::TAKE);

        $eventId = $this->connection()->fetchOne('SELECT id FROM ticket_event WHERE ticket_id = ?', [$this->ticketId($ticket)]);
        $messages = $this->queuedMessages();
        $this->assertInstanceOf(TicketChanged::class, $messages[0]);
        $this->assertSame($eventId, $messages[0]->eventId->toRfc4122());
        $this->assertSame($this->member('alice@example.com')->getId(), $messages[0]->recipientId);
    }

    /**
     * @return list<string>
     */
    private function listenerClasses(string $eventName): array
    {
        $dispatcher = static::getContainer()->get(EventDispatcherInterface::class);
        $classes = [];
        foreach ($dispatcher->getListeners($eventName) as $listener) {
            \assert(\is_array($listener) && \is_object($listener[0]));
            $classes[] = $listener[0]::class;
        }

        return $classes;
    }
}
