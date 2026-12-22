<?php

namespace App\Ticket;

use App\Entity\Ticket;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Workflow\Exception\UndefinedTransitionException;
use Symfony\Component\Workflow\TransitionBlocker;

/**
 * Le seul endroit où un ticket change d'état : l'auteur est le membre connecté.
 *
 * Tout se passe dans une transaction, sur la ligne verrouillée du ticket : l'état est relu en base, donc un agent
 * qui a laissé sa page ouverte est refusé avec l'état actuel, et de deux agents simultanés, un seul passe.
 * L'historique et le message d'email (voir TicketHistory et TicketNotifier) sont écrits dans la même transaction.
 *
 * Un refus est décidé dans wrapInTransaction() : l'EntityManager est fermé ensuite, et le ticket garde en mémoire un état
 * qui n'est plus celui de la base. Rediriger vers la page du ticket, sans rien relire dans la même requête.
 */
final readonly class TicketDesk
{
    public const int COMMENT_MAX_LENGTH = 2000;

    public const string STALE = 'Ce ticket est « %s » : cette action n\'est plus possible.';
    public const string COMMENT_MISSING = 'Un commentaire est obligatoire pour cette action.';
    public const string COMMENT_TOO_LONG = 'Le commentaire dépasse 2 000 caractères.';
    public const string COMMENT_INVALID = 'Le commentaire contient des caractères non autorisés.';
    public const string NOT_POSSIBLE = 'Cette action n\'est pas possible.';

    /** Les transitions dont le commentaire est obligatoire (voir le tableau des droits). */
    private const array COMMENT_REQUIRED = [TicketWorkflow::ASK, TicketWorkflow::ANSWER, TicketWorkflow::RESOLVE, TicketWorkflow::REOPEN];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private TicketWorkflow $workflow,
        private TicketActor $actor,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Ouvre un ticket au nom du membre connecté.
     */
    public function open(string $title, string $description): Ticket
    {
        $ticket = new Ticket($title, $description, $this->actor->member(), $this->clock->now());
        $this->entityManager->persist($ticket);
        $this->entityManager->flush();

        return $ticket;
    }

    /**
     * @throws TransitionRefused            le message est affichable ; l'EntityManager est alors fermé
     * @throws UndefinedTransitionException le nom de la transition est inconnu : une erreur de programmation, jamais attrapée ici
     */
    public function apply(Ticket $ticket, string $transition, ?string $comment = null): void
    {
        [$comment, $validEncoding] = self::clean($comment);

        $this->entityManager->wrapInTransaction(function () use ($ticket, $transition, $comment, $validEncoding): void {
            // Relit la ligne et la verrouille (SELECT ... FOR UPDATE) : le second agent attend ici la fin du premier,
            // puis lit l'état qu'il a laissé.
            $this->entityManager->refresh($ticket, LockMode::PESSIMISTIC_WRITE);

            $this->checkTheStateAndTheRights($ticket, $transition);
            $this->checkTheComment($transition, $comment, $validEncoding);

            $this->workflow->apply($ticket, $transition, ['comment' => $comment]);
        });
    }

    /**
     * Mauvais état d'abord (le refus le plus utile : la page n'est plus à jour), puis le droit.
     */
    private function checkTheStateAndTheRights(Ticket $ticket, string $transition): void
    {
        $blockers = $this->workflow->buildTransitionBlockerList($ticket, $transition);
        if ($blockers->isEmpty()) {
            return;
        }
        // Le message du composant est en anglais : il n'est jamais affiché.
        if ($blockers->has(TransitionBlocker::BLOCKED_BY_MARKING)) {
            throw new TransitionRefused(\sprintf(self::STALE, $ticket->getStatus()->label()));
        }
        foreach ($blockers as $blocker) {
            $ours = \in_array($blocker->getCode(), [TicketGuard::OWN_TICKET, TicketGuard::DENIED], true);
            throw new TransitionRefused($ours ? $blocker->getMessage() : self::NOT_POSSIBLE);
        }
    }

    private function checkTheComment(string $transition, ?string $comment, bool $validEncoding): void
    {
        if (!$validEncoding) {
            throw new TransitionRefused(self::COMMENT_INVALID);
        }
        if (null === $comment) {
            if (\in_array($transition, self::COMMENT_REQUIRED, true)) {
                throw new TransitionRefused(self::COMMENT_MISSING);
            }

            return;
        }
        // Des caractères, pas des octets : « é » en compte un.
        if (mb_strlen($comment, 'UTF-8') > self::COMMENT_MAX_LENGTH) {
            throw new TransitionRefused(self::COMMENT_TOO_LONG);
        }
    }

    /**
     * Retire les espaces des bords, Unicode compris (espace insécable, espaces larges, espace idéographique,
     * caractères invisibles) ; un commentaire vide devient « absent ».
     *
     * @return array{?string, bool} le commentaire nettoyé, et false s'il est refusé : UTF-8 invalide, ou octet NUL que PostgreSQL ne sait pas écrire
     */
    private static function clean(?string $comment): array
    {
        if (null === $comment) {
            return [null, true];
        }
        if (!mb_check_encoding($comment, 'UTF-8') || str_contains($comment, "\0")) {
            return [null, false];
        }
        // Un formulaire envoie « \r\n » : le navigateur compte un caractère, pas deux. Tout devient « \n » avant de compter.
        $comment = str_replace(["\r\n", "\r"], "\n", $comment);
        $trimmed = preg_replace('/^[\s\p{Z}\x{200B}-\x{200D}\x{2060}\x{FEFF}]+|[\s\p{Z}\x{200B}-\x{200D}\x{2060}\x{FEFF}]+$/u', '', $comment) ?? $comment;

        return ['' === $trimmed ? null : $trimmed, true];
    }
}
