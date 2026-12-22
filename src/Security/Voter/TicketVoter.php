<?php

namespace App\Security\Voter;

use App\Entity\Member;
use App\Entity\Ticket;
use App\Ticket\TicketWorkflow;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Qui a le droit de faire quoi, par transition : attributs « ticket.take », « ticket.ask », etc.
 * La règle du propre ticket n'est pas ici : elle est dans TicketGuard, qui passe avant.
 *
 * @extends Voter<string, Ticket>
 */
final class TicketVoter extends Voter
{
    public const string PREFIX = 'ticket.';

    public const string AGENT_ONLY = 'Seul un agent peut faire cette action.';
    public const string TICKET_AGENT_ONLY = 'Seul l\'agent qui suit ce ticket peut faire cette action.';
    public const string REQUESTER_ONLY = 'Seul le demandeur peut faire cette action.';
    public const string REQUESTER_OR_MANAGER = 'Seuls le demandeur ou un responsable peuvent faire cette action.';

    public function __construct(private readonly RoleHierarchyInterface $roleHierarchy)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $subject instanceof Ticket && str_starts_with($attribute, self::PREFIX);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof Member) {
            $vote?->addReason('Il faut être connecté.');

            return false;
        }

        // Les rôles passent par la hiérarchie : un responsable est aussi agent.
        $roles = $this->roleHierarchy->getReachableRoleNames($token->getRoleNames());
        $isAgent = \in_array(Member::ROLE_AGENT, $roles, true);
        $isManager = \in_array(Member::ROLE_MANAGER, $roles, true);
        $isRequester = $subject->getRequester()->is($user);
        $isTicketAgent = $subject->getAgent()?->is($user) ?? false;

        [$granted, $reason] = match (substr($attribute, \strlen(self::PREFIX))) {
            TicketWorkflow::TAKE => [$isAgent, self::AGENT_ONLY],
            TicketWorkflow::ASK, TicketWorkflow::RESUME, TicketWorkflow::RESOLVE => [$isTicketAgent || $isManager, self::TICKET_AGENT_ONLY],
            TicketWorkflow::ANSWER, TicketWorkflow::REOPEN, TicketWorkflow::CANCEL => [$isRequester, self::REQUESTER_ONLY],
            TicketWorkflow::CLOSE => [$isRequester || $isManager, self::REQUESTER_OR_MANAGER],
            default => [false, 'Cette action n\'existe pas.'],
        };

        if (!$granted) {
            $vote?->addReason($reason);
        }

        return $granted;
    }
}
