<?php

namespace App\Tests\Ticket;

use App\Ticket\TicketStatus;
use App\Ticket\TicketWorkflow;
use App\Ticket\TransitionRefused;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Workflow\Exception\UndefinedTransitionException;

class TicketDeskTest extends DeskTestCase
{
    public function testTakingSetsTheAgentAndWritesTheHistory(): void
    {
        $ticket = $this->ticket('alice@example.com');
        $id = $this->ticketId($ticket);
        $this->logIn('chloe@example.com');

        $this->desk->apply($ticket, TicketWorkflow::TAKE);

        $this->assertSame('open', $this->statusOf($id));
        $this->assertSame('chloe@example.com', $this->agentEmail($id));
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT e.transition, e.from_status, e.to_status, e.comment, e.occurred_at, m.email FROM ticket_event e JOIN member m ON m.id = e.actor_id WHERE e.ticket_id = ?',
            [$id],
        );
        $this->assertSame([[
            'transition' => 'take',
            'from_status' => 'new',
            'to_status' => 'open',
            'comment' => null,
            'occurred_at' => self::NOW,
            'email' => 'chloe@example.com',
        ]], $rows);
        $this->assertSame(1, $this->queuedCount());
    }

    public function testOpenCreatesANewTicketForTheLoggedInMember(): void
    {
        $this->logIn('alice@example.com');

        $ticket = $this->desk->open('Clavier cassé', 'La touche Entrée ne répond plus.');

        $this->assertSame(TicketStatus::New, $ticket->getStatus());
        $this->assertSame('alice@example.com', $ticket->getRequester()->getEmail());
        $this->assertSame(self::NOW, $ticket->getCreatedAt()->format('Y-m-d H:i:s'));
        $this->assertSame('new', $this->statusOf($this->ticketId($ticket)));
    }

    public function testOpenNeedsALoggedInMember(): void
    {
        $this->expectException(\LogicException::class);

        $this->desk->open('Clavier cassé', 'La touche Entrée ne répond plus.');
    }

    #[DataProvider('refusals')]
    public function testARefusalWritesNothing(string $email, TicketStatus $status, ?string $agent, string $transition, ?string $comment, string $message): void
    {
        $ticket = $this->ticket('alice@example.com', $status, $agent);
        $id = $this->ticketId($ticket);
        $this->logIn($email);

        try {
            $this->desk->apply($ticket, $transition, $comment);
            $this->fail('Le refus attendu n\'a pas eu lieu.');
        } catch (TransitionRefused $e) {
            $this->assertSame($message, $e->getMessage());
        }

        // Relu en base par la connexion : l'EntityManager du bureau est fermé, et l'objet garde un état faux en mémoire.
        $this->assertSame($status->value, $this->statusOf($id));
        $this->assertSame($agent, $this->agentEmail($id));
        $this->assertSame(0, $this->eventCount($id));
        $this->assertSame(0, $this->queuedCount());
    }

    /**
     * @return iterable<string, array{string, TicketStatus, ?string, string, ?string, string}>
     */
    public static function refusals(): iterable
    {
        $stale = 'Ce ticket est « %s » : cette action n\'est plus possible.';

        yield 'mauvais état' => ['chloe@example.com', TicketStatus::Resolved, 'david@example.com', 'take', null, \sprintf($stale, 'Résolu')];
        yield 'mauvais état, avec le bon libellé' => ['chloe@example.com', TicketStatus::Waiting, 'chloe@example.com', 'resolve', 'Fait.', \sprintf($stale, 'En attente')];
        yield 'le mauvais état passe avant le droit' => ['bob@example.com', TicketStatus::Closed, 'chloe@example.com', 'resolve', null, \sprintf($stale, 'Clos')];
        yield 'le mauvais état passe avant le commentaire' => ['chloe@example.com', TicketStatus::Cancelled, null, 'ask', null, \sprintf($stale, 'Annulé')];
        yield 'pas le droit' => ['bob@example.com', TicketStatus::New, null, 'take', null, 'Seul un agent peut faire cette action.'];
        yield 'le droit passe avant le commentaire' => ['bob@example.com', TicketStatus::Open, 'chloe@example.com', 'ask', null, 'Seul l\'agent qui suit ce ticket peut faire cette action.'];
        yield 'le droit passe avant la longueur' => ['bob@example.com', TicketStatus::Open, 'chloe@example.com', 'resolve', str_repeat('a', 2001), 'Seul l\'agent qui suit ce ticket peut faire cette action.'];
        yield 'son propre ticket' => ['alice@example.com', TicketStatus::New, null, 'take', null, 'Vous ne pouvez pas traiter votre propre demande.'];
        yield 'reprise sans commentaire' => ['chloe@example.com', TicketStatus::Waiting, 'chloe@example.com', 'resume', null, 'Un commentaire est obligatoire pour cette action.'];
        yield 'reprise par le demandeur' => ['alice@example.com', TicketStatus::Waiting, 'chloe@example.com', 'resume', 'Je reprends.', 'Vous ne pouvez pas traiter votre propre demande.'];
        yield 'reprise par un autre agent' => ['david@example.com', TicketStatus::Waiting, 'chloe@example.com', 'resume', 'Je reprends.', 'Seul l\'agent qui suit ce ticket peut faire cette action.'];
        yield 'reprise d\'un ticket qui n\'attend plus' => ['chloe@example.com', TicketStatus::Open, 'chloe@example.com', 'resume', 'Je reprends.', \sprintf($stale, 'En cours')];
        yield 'commentaire manquant' => ['chloe@example.com', TicketStatus::Open, 'chloe@example.com', 'ask', null, 'Un commentaire est obligatoire pour cette action.'];
    }

    public function testAnEnglishReasonNeverLeaks(): void
    {
        $ticket = $this->ticket('alice@example.com', TicketStatus::Closed);
        $this->logIn('chloe@example.com');

        try {
            $this->desk->apply($ticket, TicketWorkflow::TAKE);
            $this->fail('Le refus attendu n\'a pas eu lieu.');
        } catch (TransitionRefused $e) {
            $this->assertStringNotContainsString('Transition', $e->getMessage());
            $this->assertStringNotContainsString('blocked', strtolower($e->getMessage()));
            $this->assertNull($e->getPrevious());
        }
    }

    public function testAStalePageIsRefusedWithTheCurrentStatus(): void
    {
        $ticket = $this->ticket('alice@example.com', TicketStatus::Open, 'chloe@example.com');
        $id = $this->ticketId($ticket);
        $this->logIn('chloe@example.com');
        // Un autre agent résout le ticket pendant que la page de Chloé reste ouverte : en mémoire, il est toujours « En cours ».
        $this->connection()->executeStatement("UPDATE ticket SET status = 'resolved' WHERE id = ?", [$id]);
        $this->assertSame(TicketStatus::Open, $ticket->getStatus());

        try {
            $this->desk->apply($ticket, TicketWorkflow::RESOLVE, 'Je le résous aussi.');
            $this->fail('Le refus attendu n\'a pas eu lieu.');
        } catch (TransitionRefused $e) {
            $this->assertSame('Ce ticket est « Résolu » : cette action n\'est plus possible.', $e->getMessage());
        }

        $this->assertSame(0, $this->eventCount($id));
        $this->assertSame(0, $this->queuedCount());
    }

    public function testResumingKeepsTheAgentAndWritesItsOwnHistoryLine(): void
    {
        $ticket = $this->ticket('alice@example.com', TicketStatus::Waiting, 'chloe@example.com');
        $id = $this->ticketId($ticket);
        $this->logIn('emma@example.com');

        $this->desk->apply($ticket, TicketWorkflow::RESUME, '  Plus de réponse depuis une semaine.  ');

        $this->assertSame('open', $this->statusOf($id));
        $this->assertSame('chloe@example.com', $this->agentEmail($id), 'Le responsable qui reprend ne devient pas l\'agent.');
        $this->assertSame(
            [['transition' => 'resume', 'from_status' => 'waiting', 'to_status' => 'open', 'comment' => 'Plus de réponse depuis une semaine.']],
            $this->connection()->fetchAllAssociative('SELECT transition, from_status, to_status, comment FROM ticket_event WHERE ticket_id = ?', [$id]),
        );
        $this->assertSame(1, $this->queuedCount());
    }

    public function testAFailureAfterTheChangeRollsEverythingBack(): void
    {
        $this->assertFailureRollsEverythingBack(FailureSwitch::AFTER_THE_CHANGE);
    }

    public function testAFailureWhileQueueingRollsEverythingBack(): void
    {
        $this->assertFailureRollsEverythingBack(FailureSwitch::WHILE_QUEUEING);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function failuresOfAClosure(): iterable
    {
        yield 'au second message' => [FailureSwitch::WHILE_QUEUEING_THE_SECOND];
        yield 'après le changement, les deux messages étant en file' => [FailureSwitch::AFTER_THE_CHANGE];
    }

    #[DataProvider('failuresOfAClosure')]
    public function testAFailureDuringAClosureRemovesBothMessages(string $when): void
    {
        // Un responsable clôt : un message pour le demandeur, un pour l'agent. Le premier est déjà en file quand la panne survient.
        $ticket = $this->ticket('alice@example.com', TicketStatus::Resolved, 'chloe@example.com');
        $id = $this->ticketId($ticket);
        $this->logIn('emma@example.com');
        static::getContainer()->get(FailureSwitch::class)->arm($when);

        try {
            $this->desk->apply($ticket, TicketWorkflow::CLOSE);
            $this->fail('La panne simulée n\'a pas eu lieu.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Panne simulée '.$when.'.', $e->getMessage());
        }

        $this->assertSame('resolved', $this->statusOf($id));
        $this->assertSame(0, $this->eventCount($id));
        $this->assertSame(0, $this->queuedCount(), 'Ni le premier message ni le second.');
    }

    private function assertFailureRollsEverythingBack(string $when): void
    {
        $ticket = $this->ticket('alice@example.com');
        $id = $this->ticketId($ticket);
        $this->logIn('chloe@example.com');
        static::getContainer()->get(FailureSwitch::class)->arm($when);

        try {
            $this->desk->apply($ticket, TicketWorkflow::TAKE);
            $this->fail('La panne simulée n\'a pas eu lieu.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Panne simulée '.$when.'.', $e->getMessage());
        }

        $this->assertSame('new', $this->statusOf($id));
        $this->assertNull($this->agentEmail($id));
        $this->assertSame(0, $this->eventCount($id));
        $this->assertSame(0, $this->queuedCount());
    }

    /**
     * @param string|null $stored le commentaire écrit dans l'historique, ou null si le bureau doit refuser
     */
    #[DataProvider('comments')]
    public function testCommentRules(?string $comment, ?string $stored, ?string $refusal = null): void
    {
        $ticket = $this->ticket('alice@example.com', TicketStatus::Open, 'chloe@example.com');
        $id = $this->ticketId($ticket);
        $this->logIn('chloe@example.com');

        if (null !== $refusal) {
            $this->expectException(TransitionRefused::class);
            $this->expectExceptionMessage($refusal);
        }
        $this->desk->apply($ticket, TicketWorkflow::RESOLVE, $comment);

        $this->assertSame($stored, $this->connection()->fetchOne('SELECT comment FROM ticket_event WHERE ticket_id = ?', [$id]));
    }

    /**
     * @return iterable<string, array{?string, ?string, 2?: string}>
     */
    public static function comments(): iterable
    {
        $missing = 'Un commentaire est obligatoire pour cette action.';
        $tooLong = 'Le commentaire dépasse 2 000 caractères.';
        $unicodeSpaces = "\u{00A0}\u{2003}\u{202F}\u{3000}\u{FEFF}";

        yield 'absent' => [null, null, $missing];
        yield 'vide' => ['', null, $missing];
        yield 'espaces' => ['    ', null, $missing];
        yield 'retours à la ligne et tabulations' => ["\r\n\t \n", null, $missing];
        yield 'espaces Unicode' => [$unicodeSpaces, null, $missing];
        yield 'espaces retirés des bords' => ["  \n Réglé.\t ", 'Réglé.'];
        yield 'espaces Unicode retirés des bords' => [$unicodeSpaces.'Réglé.'.$unicodeSpaces, 'Réglé.'];
        yield 'espace du milieu gardé' => ['Une  ligne'."\n\n".'et une autre', 'Une  ligne'."\n\n".'et une autre'];
        yield '2 000 caractères' => [str_repeat('a', 2000), str_repeat('a', 2000)];
        yield 'retours à la ligne \r\n comptés pour un, 2 000 caractères' => [str_repeat("x\r\n", 999).'xy', str_repeat("x\n", 999).'xy'];
        yield 'retours à la ligne \r\n comptés pour un, 2 001 caractères' => [str_repeat("x\r\n", 999).'xyz', null, $tooLong];
        yield 'retour à la ligne \r seul converti' => ["Ligne 1\rLigne 2", "Ligne 1\nLigne 2"];
        yield '2 001 caractères' => [str_repeat('a', 2001), null, $tooLong];
        yield '2 000 caractères, espaces des bords non comptés' => ['  '.str_repeat('a', 2000).$unicodeSpaces, str_repeat('a', 2000)];
        yield '2 000 caractères de 2 octets (4 000 octets)' => [str_repeat('é', 2000), str_repeat('é', 2000)];
        yield '2 001 caractères de 2 octets' => [str_repeat('é', 2001), null, $tooLong];
        yield '2 000 caractères de 4 octets' => [str_repeat("\u{1F600}", 2000), str_repeat("\u{1F600}", 2000)];
        yield 'HTML gardé tel quel (échappé à l\'affichage)' => ['<b>gras</b> & <script>x</script>', '<b>gras</b> & <script>x</script>'];
        yield 'UTF-8 invalide' => ["Mauvais \xC3\x28 octet", null, 'Le commentaire contient des caractères non autorisés.'];
        yield 'octet NUL' => ["Avant\0Après", null, 'Le commentaire contient des caractères non autorisés.'];
    }

    public function testAnOptionalCommentMadeOfSpacesIsStoredAsNothing(): void
    {
        $ticket = $this->ticket('alice@example.com', TicketStatus::Resolved, 'chloe@example.com');
        $id = $this->ticketId($ticket);
        $this->logIn('alice@example.com');

        $this->desk->apply($ticket, TicketWorkflow::CLOSE, "  \u{00A0} ");

        $this->assertSame('closed', $this->statusOf($id));
        $this->assertNull($this->connection()->fetchOne('SELECT comment FROM ticket_event WHERE ticket_id = ?', [$id]));
    }

    public function testAnUnknownTransitionIsNotCaught(): void
    {
        $ticket = $this->ticket('alice@example.com');
        $this->logIn('chloe@example.com');

        $this->expectException(UndefinedTransitionException::class);

        $this->desk->apply($ticket, 'inconnue');
    }

    public function testTheDeskWorksAgainOnceTheEntityManagerIsReset(): void
    {
        $ticket = $this->ticket('alice@example.com', TicketStatus::Closed);
        $this->logIn('chloe@example.com');
        try {
            $this->desk->apply($ticket, TicketWorkflow::TAKE);
            $this->fail('Le refus attendu n\'a pas eu lieu.');
        } catch (TransitionRefused) {
        }
        $this->assertFalse($this->entityManager->isOpen(), 'Un refus décidé dans la transaction ferme l\'EntityManager : le contrôleur redirige.');

        // Ce que fait le noyau entre deux requêtes d'un même processus (FrankenPHP, worker).
        static::getContainer()->get('doctrine')->resetManager();
        $other = $this->ticket('bob@example.com');
        $this->logIn('chloe@example.com');

        $this->desk->apply($other, TicketWorkflow::TAKE);

        $this->assertSame('open', $this->statusOf($this->ticketId($other)));
    }
}
