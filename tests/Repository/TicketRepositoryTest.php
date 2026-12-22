<?php

namespace App\Tests\Repository;

use App\DataFixtures\AppFixtures;
use App\Entity\Member;
use App\Entity\Ticket;
use App\Repository\TicketRepository;
use App\Ticket\TicketStatus;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class TicketRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private TicketRepository $tickets;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        static::getContainer()->get(AppFixtures::class)->load($this->entityManager);
        $this->entityManager->clear();
        $this->tickets = static::getContainer()->get(TicketRepository::class);
    }

    public function testAMemberSeesOnlyTheirTickets(): void
    {
        $alice = $this->member('alice@example.com');

        $visible = iterator_to_array($this->tickets->findVisibleTo($alice, null, 1));

        $this->assertCount(5, $visible);
        foreach ($visible as $ticket) {
            $this->assertSame('alice@example.com', $ticket->getRequester()->getEmail());
        }
    }

    public function testAMemberCannotOpenSomeoneElsesTicket(): void
    {
        $alice = $this->member('alice@example.com');
        $bobTicket = $this->ticket('L\'imprimante du 2e étage n\'imprime plus');
        $aliceTicket = $this->ticket('Demande d\'un second écran');

        $this->assertNull($this->tickets->findOneVisibleTo($this->idOf($bobTicket), $alice));
        $this->assertSame($aliceTicket, $this->tickets->findOneVisibleTo($this->idOf($aliceTicket), $alice));
    }

    public function testAgentsAndManagersSeeEveryTicket(): void
    {
        $bobTicket = $this->ticket('L\'imprimante du 2e étage n\'imprime plus');

        foreach (['chloe@example.com', 'david@example.com', 'emma@example.com'] as $email) {
            $member = $this->member($email);

            $this->assertCount(11, $this->tickets->findVisibleTo($member, null, 1), $email);
            $this->assertSame($bobTicket, $this->tickets->findOneVisibleTo($this->idOf($bobTicket), $member), $email);
        }
    }

    public function testAnUnknownTicketIsNotFound(): void
    {
        $this->assertNull($this->tickets->findOneVisibleTo(1_000_000, $this->member('emma@example.com')));
    }

    public function testTicketsAreFilteredByStatus(): void
    {
        $emma = $this->member('emma@example.com');

        $waiting = $this->tickets->findVisibleTo($emma, TicketStatus::Waiting, 1);

        $this->assertCount(2, $waiting);
        foreach ($waiting as $ticket) {
            $this->assertSame(TicketStatus::Waiting, $ticket->getStatus());
        }
        $this->assertCount(0, $this->tickets->findVisibleTo($this->member('alice@example.com'), TicketStatus::Cancelled, 1));
    }

    public function testMostRecentTicketsComeFirstTwentyPerPage(): void
    {
        $alice = $this->member('alice@example.com');
        for ($i = 1; $i <= 20; ++$i) {
            $this->entityManager->persist(new Ticket('Ticket '.$i, 'Texte', $alice, new \DateTimeImmutable('2027-01-01 09:00:00 UTC')->modify("+$i minutes")));
        }
        $this->entityManager->flush();
        $this->entityManager->clear();
        $emma = $this->member('emma@example.com');

        $firstPage = iterator_to_array($this->tickets->findVisibleTo($emma, null, 1), false);
        $secondPage = iterator_to_array($this->tickets->findVisibleTo($emma, null, 2), false);

        $this->assertCount(20, $firstPage);
        $this->assertCount(11, $secondPage);
        $this->assertSame('Ticket 20', $firstPage[0]->getTitle());
        $this->assertSame('Ticket 1', $firstPage[19]->getTitle());
        $this->assertSame(31, $this->tickets->findVisibleTo($emma, null, 1)->count());
        // Le plus ancien de tous : le premier ticket des données de démonstration.
        $this->assertSame('Impossible de me connecter au VPN', $secondPage[10]->getTitle());
    }

    /**
     * PostgreSQL refuse FOR UPDATE sur le côté nullable d'une jointure externe : le verrouillage doit traiter un ticket sans agent
     * comme un ticket qui en a un, ce qui n'est possible que si les associations ne sont jamais jointes d'office.
     */
    public function testATicketCanBeLockedWhetherItHasAnAgentOrNot(): void
    {
        $metadata = $this->entityManager->getClassMetadata(Ticket::class);
        $this->assertSame(ClassMetadata::FETCH_LAZY, $metadata->associationMappings['requester']->fetch);
        $this->assertSame(ClassMetadata::FETCH_LAZY, $metadata->associationMappings['agent']->fetch);

        foreach (['Impossible de me connecter au VPN', 'Demande d\'un second écran'] as $title) {
            $ticket = $this->ticket($title);

            $this->entityManager->wrapInTransaction(fn () => $this->entityManager->refresh($ticket, LockMode::PESSIMISTIC_WRITE));

            $this->assertSame($title, $ticket->getTitle());
        }
    }

    private function member(string $email): Member
    {
        return $this->entityManager->getRepository(Member::class)->findOneBy(['email' => $email]) ?? throw new \LogicException($email);
    }

    private function ticket(string $title): Ticket
    {
        return $this->entityManager->getRepository(Ticket::class)->findOneBy(['title' => $title]) ?? throw new \LogicException($title);
    }

    private function idOf(Ticket $ticket): int
    {
        return $ticket->getId() ?? throw new \LogicException('Le ticket n\'est pas enregistré.');
    }
}
