<?php

namespace App\Tests\DataFixtures;

use App\DataFixtures\AppFixtures;
use App\Entity\Member;
use App\Entity\Ticket;
use App\Repository\TicketEventRepository;
use App\Ticket\TicketStatus;
use App\Ticket\TicketWorkflow;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

class AppFixturesTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        static::getContainer()->get(AppFixtures::class)->load($this->entityManager);
        $this->entityManager->clear();
    }

    public function testFixturesCoverEveryStatus(): void
    {
        $covered = array_map(static fn (Ticket $ticket) => $ticket->getStatus(), $this->entityManager->getRepository(Ticket::class)->findAll());

        foreach (TicketStatus::cases() as $status) {
            $this->assertContains($status, $covered, $status->value);
        }
    }

    public function testEveryHistoryLeadsToTheStatusOfItsTicket(): void
    {
        $events = static::getContainer()->get(TicketEventRepository::class);

        foreach ($this->entityManager->getRepository(Ticket::class)->findAll() as $ticket) {
            $history = $events->findHistory($ticket);

            $expected = TicketStatus::New;
            foreach ($history as $event) {
                $this->assertSame($expected, $event->getFromStatus(), $ticket->getTitle());
                $expected = $event->getToStatus();
            }
            $this->assertSame($expected, $ticket->getStatus(), $ticket->getTitle());
            // Un ticket neuf n'a pas d'historique : l'ouverture n'est pas une transition.
            $this->assertSame([] === $history, TicketStatus::New === $ticket->getStatus(), $ticket->getTitle());
        }
    }

    public function testEveryHistoryFollowsTheWorkflowDefinition(): void
    {
        $transitions = [];
        foreach (static::getContainer()->get(TicketWorkflow::class)->getDefinition()->getTransitions() as $transition) {
            $transitions[$transition->getName()] = [$transition->getFroms(), $transition->getTos()];
        }
        $events = static::getContainer()->get(TicketEventRepository::class);

        $checked = 0;
        foreach ($this->entityManager->getRepository(Ticket::class)->findAll() as $ticket) {
            foreach ($events->findHistory($ticket) as $event) {
                $this->assertArrayHasKey($event->getTransition(), $transitions, $ticket->getTitle());
                $this->assertSame(
                    $transitions[$event->getTransition()],
                    [[$event->getFromStatus()->value], [$event->getToStatus()->value]],
                    $ticket->getTitle().' : '.$event->getTransition(),
                );
                ++$checked;
            }
        }
        $this->assertGreaterThan(0, $checked);
    }

    public function testAnAgentIsSetOnceTheTicketHasBeenTaken(): void
    {
        foreach ($this->entityManager->getRepository(Ticket::class)->findAll() as $ticket) {
            $taken = !\in_array($ticket->getStatus(), [TicketStatus::New, TicketStatus::Cancelled], true);

            $this->assertSame($taken, null !== $ticket->getAgent(), $ticket->getTitle());
            // Personne ne prend son propre ticket.
            $this->assertNotSame($ticket->getRequester(), $ticket->getAgent(), $ticket->getTitle());
        }
    }

    public function testNamedAccountsHaveTheirRoles(): void
    {
        $expected = [
            'alice@example.com' => ['ROLE_USER'],
            'bob@example.com' => ['ROLE_USER'],
            'chloe@example.com' => ['ROLE_AGENT', 'ROLE_USER'],
            'david@example.com' => ['ROLE_AGENT', 'ROLE_USER'],
            'emma@example.com' => ['ROLE_MANAGER', 'ROLE_USER'],
        ];

        $members = $this->entityManager->getRepository(Member::class)->findAll();

        $this->assertCount(\count($expected), $members);
        foreach ($members as $member) {
            $this->assertSame($expected[$member->getEmail()], $member->getRoles(), $member->getEmail());
        }
    }

    public function testEveryAccountHasTheDemonstrationPassword(): void
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        foreach ($this->entityManager->getRepository(Member::class)->findAll() as $member) {
            $this->assertTrue($hasher->isPasswordValid($member, 'motdepasse'), $member->getEmail());
        }
    }

    public function testDatesAreFixed(): void
    {
        $ticket = $this->entityManager->getRepository(Ticket::class)->findOneBy(['title' => 'Impossible de me connecter au VPN']);

        $this->assertSame('2026-12-14T09:00:00+00:00', $ticket?->getCreatedAt()->format(\DATE_ATOM));
    }
}
