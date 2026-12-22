<?php

namespace App\Tests\Ticket;

use App\DataFixtures\AppFixtures;
use App\Entity\Member;
use App\Entity\Ticket;
use App\Ticket\TicketDesk;
use App\Ticket\TicketStatus;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Socle des tests du bureau des tickets : les données de démonstration, une heure figée, la vraie file Doctrine.
 *
 * Après un refus, l'EntityManager du bureau est fermé (le refus est décidé dans wrapInTransaction) :
 * les relectures passent donc par la connexion DBAL, qui reste saine.
 */
abstract class DeskTestCase extends KernelTestCase
{
    use ClockSensitiveTrait;

    protected const string NOW = '2027-01-04 10:00:00';

    protected EntityManagerInterface $entityManager;
    protected TicketDesk $desk;

    protected function setUp(): void
    {
        self::mockTime(self::NOW.' UTC');
        self::bootKernel();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        static::getContainer()->get(AppFixtures::class)->load($this->entityManager);
        $this->entityManager->clear();
        $this->desk = static::getContainer()->get(TicketDesk::class);
    }

    protected function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    protected function member(string $email): Member
    {
        $member = $this->entityManager->getRepository(Member::class)->findOneBy(['email' => $email]);
        $this->assertInstanceOf(Member::class, $member);

        return $member;
    }

    protected function logIn(string $email): void
    {
        $member = $this->member($email);
        static::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($member, 'main', $member->getRoles()));
    }

    /**
     * Un ticket de plus, dans l'état voulu, sans historique : le test écrit lui-même ce dont il a besoin.
     */
    protected function ticket(string $requester, TicketStatus $status = TicketStatus::New, ?string $agent = null, string $title = 'Écran noir au démarrage'): Ticket
    {
        $ticket = new Ticket($title, 'Le poste ne démarre plus depuis hier.', $this->member($requester), new \DateTimeImmutable('2027-01-03 09:00:00 UTC'));
        if (null !== $agent) {
            $ticket->assignTo($this->member($agent));
        }
        $ticket->setStatus($status);
        $this->entityManager->persist($ticket);
        $this->entityManager->flush();

        return $ticket;
    }

    protected function ticketId(Ticket $ticket): int
    {
        return (int) $ticket->getId();
    }

    protected function statusOf(int $ticketId): string
    {
        return (string) $this->connection()->fetchOne('SELECT status FROM ticket WHERE id = ?', [$ticketId]);
    }

    protected function agentEmail(int $ticketId): ?string
    {
        $email = $this->connection()->fetchOne('SELECT m.email FROM ticket t JOIN member m ON m.id = t.agent_id WHERE t.id = ?', [$ticketId]);

        return false === $email ? null : (string) $email;
    }

    protected function eventCount(int $ticketId): int
    {
        return (int) $this->connection()->fetchOne('SELECT count(*) FROM ticket_event WHERE ticket_id = ?', [$ticketId]);
    }

    protected function queuedCount(): int
    {
        return (int) $this->connection()->fetchOne("SELECT count(*) FROM messenger_messages WHERE queue_name = 'default'");
    }

    /**
     * Les messages en file, du plus ancien au plus récent.
     *
     * @return list<object>
     */
    protected function queuedMessages(): array
    {
        $transport = static::getContainer()->get('messenger.transport.async');
        $this->assertInstanceOf(ListableReceiverInterface::class, $transport, 'Les tests utilisent la vraie file Doctrine.');

        return array_values(array_map(static fn (Envelope $envelope) => $envelope->getMessage(), [...$transport->all()]));
    }
}
