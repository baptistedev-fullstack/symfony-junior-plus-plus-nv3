<?php

namespace App\Tests\Security;

use App\Entity\Member;
use App\Entity\Ticket;
use App\Ticket\TicketWorkflow;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

class TicketVoterTest extends KernelTestCase
{
    public function testAUserThatIsNotAMemberIsRefusedWithAReason(): void
    {
        self::bootKernel();
        // Un compte du pare-feu qui n'est pas un membre de l'application, même avec le rôle d'agent.
        $user = new InMemoryUser('agent@example.com', null, [Member::ROLE_AGENT]);
        static::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        $ticket = new Ticket('Écran cassé', 'Il ne s\'allume plus.', new Member('alice@example.com', 'Alice Martin'), new \DateTimeImmutable('2027-01-03 09:00:00 UTC'));
        $decision = new AccessDecision();

        $granted = static::getContainer()->get(AuthorizationCheckerInterface::class)->isGranted('ticket.'.TicketWorkflow::TAKE, $ticket, $decision);

        $this->assertFalse($granted);
        $reasons = array_merge(...array_map(static fn ($vote) => $vote->reasons, $decision->votes));
        $this->assertSame(['Il faut être connecté.'], $reasons);
    }
}
