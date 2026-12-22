<?php

namespace App\Tests\Ticket;

use App\DataFixtures\AppFixtures;
use App\Entity\Member;
use App\Entity\Ticket;
use App\Ticket\TicketStatus;
use App\Ticket\TicketWorkflow;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Sur la vraie base : l'utilisateur connecté et le ticket ne sont pas les mêmes objets que le membre du ticket
 * (EntityManager vidé entre les deux). Les droits ne doivent pas en dépendre.
 */
class TicketIdentityTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        static::getContainer()->get(AppFixtures::class)->load($this->entityManager);
        $this->entityManager->clear();
    }

    public function testAManagerStillCannotTakeTheirOwnTicketAfterTheEntityManagerWasCleared(): void
    {
        $emma = $this->member('emma@example.com');
        $this->entityManager->persist($own = new Ticket('Badge perdu', 'Je ne le retrouve plus.', $emma, new \DateTimeImmutable('2026-12-20 09:00:00 UTC')));
        $this->entityManager->flush();
        $id = $own->getId();

        $this->logIn('emma@example.com');
        $this->entityManager->clear();
        $ticket = $this->reload($id);
        $this->assertNotSame($ticket->getRequester(), $this->loggedIn(), 'deux objets pour le même membre');

        $blockers = static::getContainer()->get(TicketWorkflow::class)->buildTransitionBlockerList($ticket, TicketWorkflow::TAKE);

        $this->assertCount(1, $blockers);
        foreach ($blockers as $blocker) {
            $this->assertSame('own_ticket', $blocker->getCode());
            $this->assertSame('Vous ne pouvez pas traiter votre propre demande.', $blocker->getMessage());
        }
    }

    public function testTheRequesterCanStillAnswerAfterTheEntityManagerWasCleared(): void
    {
        $alice = $this->member('alice@example.com');
        $ticket = new Ticket('Badge perdu', 'Je ne le retrouve plus.', $alice, new \DateTimeImmutable('2026-12-20 09:00:00 UTC'));
        $ticket->assignTo($this->member('chloe@example.com'));
        $ticket->setStatus(TicketStatus::Waiting);
        $this->entityManager->persist($ticket);
        $this->entityManager->flush();
        $id = $ticket->getId();

        $this->logIn('alice@example.com');
        $this->entityManager->clear();
        $reloaded = $this->reload($id);

        $this->assertTrue(static::getContainer()->get(TicketWorkflow::class)->can($reloaded, TicketWorkflow::ANSWER));
    }

    private function member(string $email): Member
    {
        $member = $this->entityManager->getRepository(Member::class)->findOneBy(['email' => $email]);
        $this->assertInstanceOf(Member::class, $member);

        return $member;
    }

    private function logIn(string $email): void
    {
        $member = $this->member($email);
        static::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($member, 'main', $member->getRoles()));
    }

    private function loggedIn(): Member
    {
        $user = static::getContainer()->get(TokenStorageInterface::class)->getToken()?->getUser();
        $this->assertInstanceOf(Member::class, $user);

        return $user;
    }

    private function reload(?int $id): Ticket
    {
        $ticket = $this->entityManager->find(Ticket::class, $id);
        $this->assertInstanceOf(Ticket::class, $ticket);

        return $ticket;
    }
}
