<?php

namespace App\Tests\DataFixtures;

use App\DataFixtures\AppFixtures;
use App\Entity\Member;
use App\Entity\Ticket;
use App\Entity\TicketEvent;
use App\Repository\TicketEventRepository;
use App\Ticket\TicketStatus;
use App\Ticket\TicketWorkflow;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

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

    public function testEveryHistoryReplaysThroughTheWorkflowWithTheRightsOfItsActors(): void
    {
        $workflow = static::getContainer()->get(TicketWorkflow::class);
        $tokens = static::getContainer()->get(TokenStorageInterface::class);
        $events = static::getContainer()->get(TicketEventRepository::class);

        $replayed = 0;
        foreach ($this->entityManager->getRepository(Ticket::class)->findAll() as $stored) {
            // Un ticket neuf à l'identique, rejoué événement par événement : les gardes et le voter jugent chaque acteur.
            $ticket = new Ticket($stored->getTitle(), $stored->getDescription(), $stored->getRequester(), $stored->getCreatedAt());
            foreach ($events->findHistory($stored) as $event) {
                $actor = $event->getActor();
                $tokens->setToken(new UsernamePasswordToken($actor, 'main', $actor->getRoles()));
                $context = $stored->getTitle().' : '.$event->getTransition().' par '.$actor->getEmail();

                $this->assertSame($event->getFromStatus(), $ticket->getStatus(), $context);
                $this->assertTrue($workflow->can($ticket, $event->getTransition()), $context);
                $workflow->apply($ticket, $event->getTransition());
                $this->assertSame($event->getToStatus(), $ticket->getStatus(), $context);
                if (TicketWorkflow::TAKE === $event->getTransition()) {
                    $ticket->assignTo($actor);
                }
                ++$replayed;
            }
            $this->assertSame($stored->getStatus(), $ticket->getStatus(), $stored->getTitle());
        }
        $this->assertGreaterThan(0, $replayed);
    }

    public function testTheDemonstrationDataShowsEveryTransition(): void
    {
        $used = array_values(array_unique(array_map(
            static fn (TicketEvent $event) => $event->getTransition(),
            $this->entityManager->getRepository(TicketEvent::class)->findAll(),
        )));

        $this->assertEqualsCanonicalizing(
            ['take', 'ask', 'answer', 'resume', 'resolve', 'reopen', 'close', 'cancel'],
            $used,
        );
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
