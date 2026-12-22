<?php

namespace App\Tests\Ticket;

use App\Entity\Member;
use App\Entity\TicketEvent;
use App\Message\TicketChanged;
use App\MessageHandler\SendTicketEmail;
use App\Ticket\TicketHistory;
use App\Ticket\TicketNotifier;
use App\Ticket\TicketStatus;
use App\Ticket\TicketWorkflow;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Workflow\Event\CompletedEvent;
use Symfony\Component\Workflow\Marking;
use Symfony\Component\Workflow\Transition;

class TicketNotifierTest extends DeskTestCase
{
    use MailerAssertionsTrait;

    /**
     * @param list<string> $expected les destinataires, dans l'ordre : le demandeur d'abord, puis l'agent du ticket
     */
    #[DataProvider('recipients')]
    public function testTheRightPeopleAreNotified(string $transition, TicketStatus $status, ?string $agent, string $actor, ?string $comment, array $expected, string $requester = 'alice@example.com'): void
    {
        $ticket = $this->ticket($requester, $status, $agent);
        $id = $this->ticketId($ticket);
        $this->logIn($actor);

        $this->desk->apply($ticket, $transition, $comment);

        $messages = $this->queuedMessages();
        $this->assertSame(1, $this->eventCount($id), 'L\'historique est écrit quoi qu\'il arrive.');
        $this->assertContainsOnlyInstancesOf(TicketChanged::class, $messages);
        $this->assertCount(\count($expected), $messages, 'Un message par destinataire.');
        $handler = static::getContainer()->get(SendTicketEmail::class);
        foreach ($messages as $message) {
            $handler($message);
        }
        $emails = self::getMailerMessages();
        $this->assertCount(\count($expected), $emails, 'Un email par destinataire, jamais deux à la même personne.');
        $sent = [];
        foreach ($emails as $email) {
            $this->assertInstanceOf(Email::class, $email);
            $this->assertCount(1, $email->getTo());
            $sent[] = $email->getTo()[0]->getAddress();
        }
        $this->assertSame($expected, $sent);
    }

    /**
     * Transition, état de départ, agent, auteur de l'action, commentaire, destinataires (liste vide : personne), demandeur.
     *
     * @return iterable<string, array{string, TicketStatus, ?string, string, ?string, list<string>, 6?: string}>
     */
    public static function recipients(): iterable
    {
        yield 'take : le demandeur' => ['take', TicketStatus::New, null, 'chloe@example.com', null, ['alice@example.com']];
        yield 'ask : le demandeur' => ['ask', TicketStatus::Open, 'chloe@example.com', 'chloe@example.com', 'Quel modèle de poste ?', ['alice@example.com']];
        yield 'resolve : le demandeur' => ['resolve', TicketStatus::Open, 'chloe@example.com', 'chloe@example.com', 'Pilote réinstallé.', ['alice@example.com']];
        yield 'resolve par un responsable : le demandeur' => ['resolve', TicketStatus::Open, 'chloe@example.com', 'emma@example.com', 'Pilote réinstallé.', ['alice@example.com']];
        yield 'answer : l\'agent' => ['answer', TicketStatus::Waiting, 'chloe@example.com', 'alice@example.com', 'Un portable de 2022.', ['chloe@example.com']];
        yield 'resume : le demandeur' => ['resume', TicketStatus::Waiting, 'chloe@example.com', 'chloe@example.com', 'Sans nouvelles, je reprends.', ['alice@example.com']];
        yield 'resume par un responsable : le demandeur' => ['resume', TicketStatus::Waiting, 'chloe@example.com', 'emma@example.com', 'Sans nouvelles, je reprends.', ['alice@example.com']];
        yield 'reopen : l\'agent' => ['reopen', TicketStatus::Resolved, 'chloe@example.com', 'alice@example.com', 'Le problème est revenu.', ['chloe@example.com']];
        yield 'close par le demandeur : l\'agent seul' => ['close', TicketStatus::Resolved, 'chloe@example.com', 'alice@example.com', null, ['chloe@example.com']];
        yield 'close par un responsable : le demandeur et l\'agent' => ['close', TicketStatus::Resolved, 'chloe@example.com', 'emma@example.com', null, ['alice@example.com', 'chloe@example.com']];
        yield 'close par un responsable qui est l\'agent : le demandeur seul' => ['close', TicketStatus::Resolved, 'emma@example.com', 'emma@example.com', null, ['alice@example.com']];
        yield 'close par un responsable qui est le demandeur : l\'agent seul' => ['close', TicketStatus::Resolved, 'chloe@example.com', 'emma@example.com', null, ['chloe@example.com'], 'emma@example.com'];
        yield 'close par le demandeur, sans agent : personne' => ['close', TicketStatus::Resolved, null, 'alice@example.com', null, []];
        yield 'close par un responsable, sans agent : le demandeur seul' => ['close', TicketStatus::Resolved, null, 'emma@example.com', null, ['alice@example.com']];
        yield 'cancel : personne' => ['cancel', TicketStatus::New, null, 'alice@example.com', null, []];
        yield 'jamais l\'auteur : le responsable qui suit le ticket le questionne, le demandeur est prévenu' => ['ask', TicketStatus::Open, 'emma@example.com', 'emma@example.com', 'Quelle version ?', ['alice@example.com']];
    }

    public function testTheAuthorOfAClosureIsNeverNotifiedWhoeverTheyAre(): void
    {
        // Le responsable est à la fois le demandeur et l'agent : il est l'auteur, personne n'est prévenu.
        $ticket = $this->ticket('emma@example.com', TicketStatus::Resolved, 'emma@example.com');
        $this->logIn('emma@example.com');

        $this->desk->apply($ticket, TicketWorkflow::CLOSE);

        $this->assertSame([], $this->queuedMessages());
    }

    public function testTheRequesterWhoIsAlsoTheAgentIsNotifiedOnce(): void
    {
        // Cas que le workflow interdit en pratique (personne ne prend son ticket) mais que les données peuvent contenir.
        $ticket = $this->ticket('alice@example.com', TicketStatus::Resolved, 'alice@example.com');
        $this->logIn('emma@example.com');

        $this->desk->apply($ticket, TicketWorkflow::CLOSE);

        $messages = $this->queuedMessages();
        $this->assertCount(1, $messages, 'Jamais deux emails à la même personne.');
    }

    public function testEachMessageCarriesTheEventAndOneRecipient(): void
    {
        $ticket = $this->ticket('alice@example.com', TicketStatus::Resolved, 'chloe@example.com');
        $id = $this->ticketId($ticket);
        $this->logIn('emma@example.com');

        $this->desk->apply($ticket, TicketWorkflow::CLOSE);

        $eventId = $this->connection()->fetchOne('SELECT id FROM ticket_event WHERE ticket_id = ?', [$id]);
        $messages = $this->queuedMessages();
        $this->assertCount(2, $messages);
        $recipients = [];
        foreach ($messages as $message) {
            $this->assertInstanceOf(TicketChanged::class, $message);
            $this->assertSame($eventId, $message->eventId->toRfc4122());
            $this->assertSame(['eventId', 'recipientId'], array_keys(get_object_vars($message)));
            $recipients[] = $message->recipientId;
        }
        $this->assertSame([$this->member('alice@example.com')->getId(), $this->member('chloe@example.com')->getId()], $recipients);
    }

    public function testASecondEmailThatFailsDoesNotSendTheFirstAgain(): void
    {
        // Le courrier du second destinataire échoue, puis Messenger rejoue ce message seul : le premier n'est pas renvoyé.
        $ticket = $this->ticket('alice@example.com', TicketStatus::Resolved, 'chloe@example.com');
        $this->logIn('emma@example.com');
        $this->desk->apply($ticket, TicketWorkflow::CLOSE);
        [$toRequester, $toAgent] = $this->queuedMessages();
        $this->assertInstanceOf(TicketChanged::class, $toRequester);
        $this->assertInstanceOf(TicketChanged::class, $toAgent);

        $sent = [];
        $failing = true;
        $mailer = new class($sent, $failing) implements MailerInterface {
            /**
             * @param list<string> $sent
             */
            public function __construct(private array &$sent, private bool &$failing)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                \assert($message instanceof Email);
                $to = $message->getTo()[0]->getAddress();
                if ($this->failing && 'chloe@example.com' === $to) {
                    throw new TransportException('Serveur indisponible.');
                }
                $this->sent[] = $to;
            }
        };
        $handler = new SendTicketEmail($this->entityManager, $mailer, static::getContainer()->get(UrlGeneratorInterface::class));

        $handler($toRequester);
        try {
            $handler($toAgent);
            $this->fail('Le second envoi devait échouer.');
        } catch (TransportException) {
            // Messenger garde ce message pour une nouvelle tentative.
        }
        $failing = false;
        $handler($toAgent);

        $this->assertSame(['alice@example.com', 'chloe@example.com'], $sent, 'Chaque personne reçoit un seul email.');
    }

    public function testTheSameMemberIsRecognisedWhateverTheObject(): void
    {
        // Après un EntityManager vidé, ou depuis la session, le même membre peut être un autre objet : on compare par identifiant.
        $emma = $this->member('emma@example.com');
        $asAgent = $this->ticket('alice@example.com', TicketStatus::Resolved, 'emma@example.com');
        $line = new TicketEvent($asAgent, clone $emma, 'close', TicketStatus::Resolved, TicketStatus::Closed, null, new \DateTimeImmutable());
        $this->assertNotSame($emma, $line->getActor());
        $this->assertSame(['alice@example.com'], $this->emails(TicketNotifier::recipientsOf($line)), 'L\'agent est l\'auteur : seul le demandeur est prévenu.');

        $asRequester = $this->ticket('emma@example.com', TicketStatus::Resolved, 'chloe@example.com');
        $line = new TicketEvent($asRequester, clone $emma, 'close', TicketStatus::Resolved, TicketStatus::Closed, null, new \DateTimeImmutable());
        $this->assertSame(['chloe@example.com'], $this->emails(TicketNotifier::recipientsOf($line)), 'Le demandeur est l\'auteur : seul l\'agent est prévenu.');
    }

    /**
     * @param list<Member> $members
     *
     * @return list<string>
     */
    private function emails(array $members): array
    {
        return array_map(static fn (Member $member) => $member->getEmail(), $members);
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
