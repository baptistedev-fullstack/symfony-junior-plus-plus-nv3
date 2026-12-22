<?php

namespace App\Tests\Entity;

use App\Entity\Member;
use App\Entity\Ticket;
use App\Entity\TicketEvent;
use App\Ticket\TicketStatus;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\UuidV7;

class TicketTest extends TestCase
{
    public function testANewTicketIsNewAndHasNoAgent(): void
    {
        $requester = new Member('alice@example.com', 'Alice Martin');

        $ticket = new Ticket('Écran cassé', 'Il ne s\'allume plus.', $requester, new \DateTimeImmutable('2026-12-14 09:00:00 UTC'));

        $this->assertSame(TicketStatus::New, $ticket->getStatus());
        $this->assertNull($ticket->getAgent());
        $this->assertSame($requester, $ticket->getRequester());
    }

    public function testDatesAreKeptInUtc(): void
    {
        $member = new Member('alice@example.com', 'Alice Martin');
        $parisHour = new \DateTimeImmutable('2026-12-14 10:00:00', new \DateTimeZone('Europe/Paris'));

        $ticket = new Ticket('Écran cassé', 'Il ne s\'allume plus.', $member, $parisHour);
        $event = new TicketEvent($ticket, $member, 'take', TicketStatus::New, TicketStatus::Open, null, $parisHour);

        $this->assertSame('2026-12-14T09:00:00+00:00', $ticket->getCreatedAt()->format(\DATE_ATOM));
        $this->assertSame('2026-12-14T09:00:00+00:00', $event->getOccurredAt()->format(\DATE_ATOM));
    }

    public function testAnEventHasItsIdBeforeBeingSaved(): void
    {
        $member = new Member('chloe@example.com', 'Chloé Durand', [Member::ROLE_AGENT]);
        $ticket = new Ticket('Écran cassé', 'Il ne s\'allume plus.', $member, new \DateTimeImmutable('2026-12-14 09:00:00 UTC'));

        $first = new TicketEvent($ticket, $member, 'take', TicketStatus::New, TicketStatus::Open, null, new \DateTimeImmutable('2026-12-14 11:00:00 UTC'));
        $second = new TicketEvent($ticket, $member, 'take', TicketStatus::New, TicketStatus::Open, null, new \DateTimeImmutable('2026-12-14 11:00:00 UTC'));

        $this->assertInstanceOf(UuidV7::class, $first->getId());
        $this->assertFalse($first->getId()->equals($second->getId()));
    }

    public function testAMemberAlwaysHasTheUserRole(): void
    {
        $this->assertSame(['ROLE_USER'], (new Member('alice@example.com', 'Alice Martin'))->getRoles());
        $this->assertSame(['ROLE_MANAGER', 'ROLE_USER'], (new Member('emma@example.com', 'Emma Laurent', ['ROLE_MANAGER']))->getRoles());
    }

    public function testAnEventCannotBeModified(): void
    {
        $class = new \ReflectionClass(TicketEvent::class);

        foreach ($class->getProperties() as $property) {
            $this->assertTrue($property->isReadOnly(), $property->getName().' doit être en lecture seule');
        }
        foreach ($class->getMethods() as $method) {
            $this->assertStringStartsNotWith('set', $method->getName(), 'aucun modificateur sur l\'historique');
        }
    }

    public function testAMemberIsTheSameMemberByObjectOrByIdentifier(): void
    {
        $alice = new Member('alice@example.com', 'Alice Martin');
        $this->setId($alice, 7);
        $aliceReloaded = new Member('alice@example.com', 'Alice Martin');
        $this->setId($aliceReloaded, 7);
        $bob = new Member('bob@example.com', 'Bob Lefèvre');
        $this->setId($bob, 8);

        $this->assertTrue($alice->is($alice), 'même objet');
        $this->assertTrue($alice->is($aliceReloaded), 'même identifiant, objets différents');
        $this->assertFalse($alice->is($bob), 'identifiants différents');
        $this->assertFalse($alice->is(null));
    }

    public function testTwoUnsavedMembersAreNotTheSameMember(): void
    {
        $first = new Member('alice@example.com', 'Alice Martin');
        $second = new Member('alice@example.com', 'Alice Martin');

        $this->assertTrue($first->is($first));
        $this->assertFalse($first->is($second), 'deux identifiants nuls ne sont pas égaux');
        $this->assertFalse($first->is(null));
    }

    private function setId(Member $member, int $id): void
    {
        new \ReflectionProperty(Member::class, 'id')->setValue($member, $id);
    }
}
