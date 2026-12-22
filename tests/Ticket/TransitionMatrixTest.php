<?php

namespace App\Tests\Ticket;

use App\Entity\Member;
use App\Entity\Ticket;
use App\Ticket\TicketStatus;
use App\Ticket\TicketWorkflow;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Workflow\Exception\NotEnabledTransitionException;
use Symfony\Component\Workflow\TransitionBlocker;

/**
 * La preuve du niveau : 6 états x 8 transitions x 6 profils = 288 cas.
 * Les cas permis sont écrits en dur ci-dessous, sans lire le code ; tout le reste doit être refusé.
 */
class TransitionMatrixTest extends KernelTestCase
{
    private const string REQUESTER = 'demandeur';
    private const string OTHER_MEMBER = 'autre membre';
    private const string TICKET_AGENT = 'agent du ticket';
    private const string OTHER_AGENT = 'autre agent';
    private const string MANAGER = 'responsable';
    private const string MANAGER_REQUESTER = 'responsable qui est le demandeur';

    private const array PROFILES = [self::REQUESTER, self::OTHER_MEMBER, self::TICKET_AGENT, self::OTHER_AGENT, self::MANAGER, self::MANAGER_REQUESTER];

    /**
     * Les 18 cas permis : état du ticket, transition, profil.
     *
     * @var list<array{TicketStatus, string, string}>
     */
    private const array ALLOWED = [
        [TicketStatus::New, 'take', self::TICKET_AGENT],
        [TicketStatus::New, 'take', self::OTHER_AGENT],
        [TicketStatus::New, 'take', self::MANAGER],
        [TicketStatus::Open, 'ask', self::TICKET_AGENT],
        [TicketStatus::Open, 'ask', self::MANAGER],
        [TicketStatus::Waiting, 'answer', self::REQUESTER],
        [TicketStatus::Waiting, 'answer', self::MANAGER_REQUESTER],
        [TicketStatus::Waiting, 'resume', self::TICKET_AGENT],
        [TicketStatus::Waiting, 'resume', self::MANAGER],
        [TicketStatus::Open, 'resolve', self::TICKET_AGENT],
        [TicketStatus::Open, 'resolve', self::MANAGER],
        [TicketStatus::Resolved, 'reopen', self::REQUESTER],
        [TicketStatus::Resolved, 'reopen', self::MANAGER_REQUESTER],
        [TicketStatus::Resolved, 'close', self::REQUESTER],
        [TicketStatus::Resolved, 'close', self::MANAGER],
        [TicketStatus::Resolved, 'close', self::MANAGER_REQUESTER],
        [TicketStatus::New, 'cancel', self::REQUESTER],
        [TicketStatus::New, 'cancel', self::MANAGER_REQUESTER],
    ];

    private const string DENIED_AGENT_ONLY = 'Seul un agent peut faire cette action.';
    private const string DENIED_TICKET_AGENT = 'Seul l\'agent qui suit ce ticket peut faire cette action.';
    private const string DENIED_REQUESTER = 'Seul le demandeur peut faire cette action.';
    private const string DENIED_REQUESTER_OR_MANAGER = 'Seuls le demandeur ou un responsable peuvent faire cette action.';
    private const string OWN_TICKET = 'Vous ne pouvez pas traiter votre propre demande.';

    /** @var array<string, Member> */
    private array $members;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->members = [
            self::REQUESTER => new Member('alice@example.com', 'Alice Martin'),
            self::OTHER_MEMBER => new Member('bob@example.com', 'Bob Lefèvre'),
            self::TICKET_AGENT => new Member('chloe@example.com', 'Chloé Durand', [Member::ROLE_AGENT]),
            self::OTHER_AGENT => new Member('david@example.com', 'David Moreau', [Member::ROLE_AGENT]),
            self::MANAGER => new Member('emma@example.com', 'Emma Laurent', [Member::ROLE_MANAGER]),
        ];
        // Le même responsable, mais c'est lui qui a ouvert le ticket.
        $this->members[self::MANAGER_REQUESTER] = $this->members[self::MANAGER];
    }

    /**
     * @return iterable<string, array{TicketStatus, string, string}>
     */
    public static function everyCase(): iterable
    {
        foreach (TicketStatus::cases() as $status) {
            foreach (['take', 'ask', 'answer', 'resume', 'resolve', 'reopen', 'close', 'cancel'] as $transition) {
                foreach (self::PROFILES as $profile) {
                    yield \sprintf('%s, %s, %s', $status->value, $transition, $profile) => [$status, $transition, $profile];
                }
            }
        }
    }

    public function testThereAreTwoHundredEightyEightCasesAndEighteenAllowed(): void
    {
        $this->assertCount(288, iterator_to_array(self::everyCase()));
        $this->assertCount(18, self::ALLOWED);
        $this->assertSame(18, \count(array_unique(array_map(static fn (array $case) => implode('|', [$case[0]->value, $case[1], $case[2]]), self::ALLOWED))));
    }

    #[DataProvider('everyCase')]
    public function testTransition(TicketStatus $status, string $transition, string $profile): void
    {
        $ticket = $this->ticketFor($status, $profile);
        $expected = \in_array([$status, $transition, $profile], self::ALLOWED, true);

        $this->assertSame($expected, $this->workflow()->can($ticket, $transition));
    }

    public function testAnAllowedTransitionMovesTheTicketAndAForbiddenOneDoesNot(): void
    {
        $ticket = $this->ticketFor(TicketStatus::New, self::TICKET_AGENT);
        // Une prise écrit l'agent et l'historique, et prévient le demandeur par son identifiant : les deux doivent exister en base.
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($this->members[self::TICKET_AGENT]);
        $entityManager->persist($this->members[self::REQUESTER]);
        $entityManager->flush();
        $this->workflow()->apply($ticket, 'take');
        $this->assertSame(TicketStatus::Open, $ticket->getStatus());

        $this->expectException(NotEnabledTransitionException::class);
        $this->workflow()->apply($ticket, 'cancel');
    }

    /**
     * @return iterable<string, array{TicketStatus, string, string, string, string}>
     */
    public static function refusals(): iterable
    {
        yield 'un membre prend' => [TicketStatus::New, 'take', self::OTHER_MEMBER, self::DENIED_AGENT_ONLY, 'denied'];
        yield 'un demandeur membre prend son ticket : propre ticket d\'abord' => [TicketStatus::New, 'take', self::REQUESTER, self::OWN_TICKET, 'own_ticket'];
        yield 'un responsable prend son ticket' => [TicketStatus::New, 'take', self::MANAGER_REQUESTER, self::OWN_TICKET, 'own_ticket'];
        yield 'un responsable questionne son ticket' => [TicketStatus::Open, 'ask', self::MANAGER_REQUESTER, self::OWN_TICKET, 'own_ticket'];
        yield 'un responsable résout son ticket' => [TicketStatus::Open, 'resolve', self::MANAGER_REQUESTER, self::OWN_TICKET, 'own_ticket'];
        yield 'un autre agent questionne' => [TicketStatus::Open, 'ask', self::OTHER_AGENT, self::DENIED_TICKET_AGENT, 'denied'];
        yield 'un autre agent résout' => [TicketStatus::Open, 'resolve', self::OTHER_AGENT, self::DENIED_TICKET_AGENT, 'denied'];
        yield 'un autre membre répond' => [TicketStatus::Waiting, 'answer', self::OTHER_MEMBER, self::DENIED_REQUESTER, 'denied'];
        yield 'un responsable répond à la place' => [TicketStatus::Waiting, 'answer', self::MANAGER, self::DENIED_REQUESTER, 'denied'];
        yield 'un demandeur membre reprend son ticket : propre ticket d\'abord' => [TicketStatus::Waiting, 'resume', self::REQUESTER, self::OWN_TICKET, 'own_ticket'];
        yield 'un responsable reprend son ticket' => [TicketStatus::Waiting, 'resume', self::MANAGER_REQUESTER, self::OWN_TICKET, 'own_ticket'];
        yield 'un autre agent reprend' => [TicketStatus::Waiting, 'resume', self::OTHER_AGENT, self::DENIED_TICKET_AGENT, 'denied'];
        yield 'un autre membre reprend' => [TicketStatus::Waiting, 'resume', self::OTHER_MEMBER, self::DENIED_TICKET_AGENT, 'denied'];
        yield 'un agent rouvre' => [TicketStatus::Resolved, 'reopen', self::TICKET_AGENT, self::DENIED_REQUESTER, 'denied'];
        yield 'un responsable annule' => [TicketStatus::New, 'cancel', self::MANAGER, self::DENIED_REQUESTER, 'denied'];
        yield 'un autre membre clôt' => [TicketStatus::Resolved, 'close', self::OTHER_MEMBER, self::DENIED_REQUESTER_OR_MANAGER, 'denied'];
        yield 'un agent clôt' => [TicketStatus::Resolved, 'close', self::TICKET_AGENT, self::DENIED_REQUESTER_OR_MANAGER, 'denied'];
    }

    #[DataProvider('refusals')]
    public function testRefusalReasonIsExact(TicketStatus $status, string $transition, string $profile, string $message, string $code): void
    {
        $blockers = $this->workflow()->buildTransitionBlockerList($this->ticketFor($status, $profile), $transition);

        // Une seule raison, la bonne.
        $this->assertCount(1, $blockers);
        foreach ($blockers as $blocker) {
            $this->assertSame($message, $blocker->getMessage());
            $this->assertSame($code, $blocker->getCode());
        }
    }

    public function testWrongStatusIsBlockedByTheMarkingNotByTheRights(): void
    {
        $blockers = $this->workflow()->buildTransitionBlockerList($this->ticketFor(TicketStatus::Closed, self::REQUESTER), 'cancel');

        $this->assertCount(1, $blockers);
        foreach ($blockers as $blocker) {
            $this->assertSame(TransitionBlocker::BLOCKED_BY_MARKING, $blocker->getCode());
        }
    }

    private function workflow(): TicketWorkflow
    {
        return static::getContainer()->get(TicketWorkflow::class);
    }

    /**
     * Le ticket est ouvert par Alice (ou par le responsable) et suivi par l'agent du ticket, quel que soit l'état ;
     * le profil donné est la personne connectée.
     */
    private function ticketFor(TicketStatus $status, string $profile): Ticket
    {
        $requester = self::MANAGER_REQUESTER === $profile ? $this->members[self::MANAGER] : $this->members[self::REQUESTER];
        $ticket = new Ticket('Écran cassé', 'Il ne s\'allume plus.', $requester, new \DateTimeImmutable('2026-12-14 09:00:00 UTC'));
        $ticket->assignTo($this->members[self::TICKET_AGENT]);
        $ticket->setStatus($status);

        $user = $this->members[$profile];
        static::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        return $ticket;
    }
}
