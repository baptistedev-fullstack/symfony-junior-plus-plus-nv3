<?php

namespace App\Tests\Ticket;

use App\Entity\TicketEvent;
use App\Message\TicketChanged;
use App\MessageHandler\SendTicketEmail;
use App\Ticket\TicketHistory;
use App\Ticket\TicketNotifier;
use App\Ticket\TicketStatus;
use App\Ticket\TicketWorkflow;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\Mime\Email;
use Symfony\Component\Workflow\Event\CompletedEvent;
use Symfony\Component\Workflow\Marking;
use Symfony\Component\Workflow\Transition;

class TicketNotifierTest extends DeskTestCase
{
    use MailerAssertionsTrait;

    #[DataProvider('recipients')]
    public function testTheRightPersonIsNotified(string $transition, TicketStatus $status, ?string $agent, string $actor, ?string $comment, ?string $expected, string $requester = 'alice@example.com'): void
    {
        $ticket = $this->ticket($requester, $status, $agent);
        $id = $this->ticketId($ticket);
        $this->logIn($actor);

        $this->desk->apply($ticket, $transition, $comment);

        $messages = $this->queuedMessages();
        $handler = static::getContainer()->get(SendTicketEmail::class);
        if (null === $expected) {
            $this->assertSame([], $messages, 'Personne n\'est prévenu.');
            $this->assertSame(1, $this->eventCount($id), 'L\'historique est écrit quand même.');

            return;
        }
        $this->assertCount(1, $messages);
        $this->assertContainsOnlyInstancesOf(TicketChanged::class, $messages);
        foreach ($messages as $message) {
            $handler($message);
        }
        $emails = self::getMailerMessages();
        $this->assertCount(1, $emails);
        $this->assertInstanceOf(Email::class, $emails[0]);
        $this->assertSame([$expected], array_map(static fn ($address) => $address->getAddress(), $emails[0]->getTo()));
    }

    /**
     * Les sept transitions : transition, état de départ, agent, auteur de l'action, commentaire, destinataire (null : personne).
     *
     * @return iterable<string, array{string, TicketStatus, ?string, string, ?string, ?string, 6?: string}>
     */
    public static function recipients(): iterable
    {
        yield 'take : le demandeur' => ['take', TicketStatus::New, null, 'chloe@example.com', null, 'alice@example.com'];
        yield 'ask : le demandeur' => ['ask', TicketStatus::Open, 'chloe@example.com', 'chloe@example.com', 'Quel modèle de poste ?', 'alice@example.com'];
        yield 'resolve : le demandeur' => ['resolve', TicketStatus::Open, 'chloe@example.com', 'chloe@example.com', 'Pilote réinstallé.', 'alice@example.com'];
        yield 'resolve par un responsable : le demandeur' => ['resolve', TicketStatus::Open, 'chloe@example.com', 'emma@example.com', 'Pilote réinstallé.', 'alice@example.com'];
        yield 'answer : l\'agent' => ['answer', TicketStatus::Waiting, 'chloe@example.com', 'alice@example.com', 'Un portable de 2022.', 'chloe@example.com'];
        yield 'reopen : l\'agent' => ['reopen', TicketStatus::Resolved, 'chloe@example.com', 'alice@example.com', 'Le problème est revenu.', 'chloe@example.com'];
        yield 'close par le demandeur : l\'agent' => ['close', TicketStatus::Resolved, 'chloe@example.com', 'alice@example.com', null, 'chloe@example.com'];
        yield 'close par un responsable : l\'agent' => ['close', TicketStatus::Resolved, 'chloe@example.com', 'emma@example.com', null, 'chloe@example.com'];
        yield 'close d\'un responsable qui est le demandeur : l\'agent' => ['close', TicketStatus::Resolved, 'chloe@example.com', 'emma@example.com', null, 'chloe@example.com', 'emma@example.com'];
        yield 'close sans agent : personne' => ['close', TicketStatus::Resolved, null, 'alice@example.com', null, null];
        yield 'cancel : personne' => ['cancel', TicketStatus::New, null, 'alice@example.com', null, null];
        yield 'jamais l\'auteur : le responsable qui suit le ticket le clôt' => ['close', TicketStatus::Resolved, 'emma@example.com', 'emma@example.com', null, null];
        yield 'jamais l\'auteur : le responsable qui suit le ticket le questionne, le demandeur est prévenu' => ['ask', TicketStatus::Open, 'emma@example.com', 'emma@example.com', 'Quelle version ?', 'alice@example.com'];
    }

    public function testTheMessageCarriesOnlyTheIdOfTheHistoryLine(): void
    {
        $ticket = $this->ticket('alice@example.com');
        $id = $this->ticketId($ticket);
        $this->logIn('chloe@example.com');

        $this->desk->apply($ticket, TicketWorkflow::TAKE);

        $eventId = $this->connection()->fetchOne('SELECT id FROM ticket_event WHERE ticket_id = ?', [$id]);
        $messages = $this->queuedMessages();
        $this->assertCount(1, $messages);
        $this->assertInstanceOf(TicketChanged::class, $messages[0]);
        $this->assertSame($eventId, $messages[0]->eventId->toRfc4122());
        $this->assertSame(['eventId'], array_keys(get_object_vars($messages[0])));
    }

    public function testTheSameMemberIsRecognisedWhateverTheObject(): void
    {
        // Après un EntityManager vidé, ou depuis la session, le même membre peut être un autre objet : on compare par identifiant.
        $emma = $this->member('emma@example.com');
        $ticket = $this->ticket('alice@example.com', TicketStatus::Resolved, 'emma@example.com');
        $line = new TicketEvent($ticket, clone $emma, 'close', TicketStatus::Resolved, TicketStatus::Closed, null, new \DateTimeImmutable());

        $this->assertNotSame($emma, $line->getActor());
        $this->assertNull(TicketNotifier::recipientOf($line), 'L\'agent est l\'auteur : personne n\'est prévenu.');
    }

    public function testANotificationWithoutAHistoryLineFailsLoudly(): void
    {
        $ticket = $this->ticket('alice@example.com', TicketStatus::Open, 'chloe@example.com');
        $this->logIn('chloe@example.com');
        $event = new CompletedEvent($ticket, new Marking(['open' => 1]), new Transition('resolve', 'open', 'resolved'));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('historique');

        static::getContainer()->get(TicketNotifier::class)($event);
    }

    public function testAHistoryLineIsUsedOnceAndOnlyForItsOwnTransition(): void
    {
        // Le service est réutilisé par le worker et FrankenPHP : la ligne d'un changement ne doit jamais servir à un autre.
        $ticket = $this->ticket('alice@example.com', TicketStatus::Open, 'chloe@example.com');
        $this->logIn('chloe@example.com');
        $take = new CompletedEvent($ticket, new Marking(['open' => 1]), new Transition('take', 'new', 'open'));
        $resolve = new CompletedEvent($ticket, new Marking(['resolved' => 1]), new Transition('resolve', 'open', 'resolved'));
        $notifier = static::getContainer()->get(TicketNotifier::class);

        static::getContainer()->get(TicketHistory::class)($take);
        try {
            $notifier($resolve);
            $this->fail('La ligne de « take » ne doit pas servir à « resolve ».');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('ne correspond pas', $e->getMessage());
        }

        // La ligne a été reprise : une seconde notification n'en retrouve aucune.
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('historique');
        $notifier($take);
    }
}
