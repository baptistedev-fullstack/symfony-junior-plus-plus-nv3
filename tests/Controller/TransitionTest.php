<?php

namespace App\Tests\Controller;

use App\Controller\TicketController;
use App\Tests\Support\TicketWebTestCase;
use App\Ticket\TicketStatus;
use App\Ticket\TicketWorkflow;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Workflow\Transition;

class TransitionTest extends TicketWebTestCase
{
    public function testAnAgentTakesATicketAndSeesTheResult(): void
    {
        $this->logIn('chloe@example.com');
        $id = $this->ticketIdByTitle('Impossible de me connecter au VPN');
        $crawler = $this->client->request('GET', '/tickets/'.$id);

        $this->client->submit($crawler->selectButton('Prendre le ticket')->form());

        $this->assertResponseStatusCodeSame(303);
        $this->assertResponseRedirects('/tickets/'.$id, 303);
        $crawler = $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash-success[role="status"]', 'En cours');
        $this->assertSame('open', $this->statusOf($id));
        $this->assertSame(1, $this->eventCount($id));
        $this->assertSelectorTextContains('.ticket-summary', 'Chloé Durand');
        $this->assertSame(['Poser une question', 'Résoudre'], $this->actionButtons($crawler));
        $this->assertSame(1, $this->queuedCount());
    }

    public function testTheCommentIsKeptAndShown(): void
    {
        $this->logIn('chloe@example.com');
        $id = $this->ticketIdByTitle('Demande d\'un second écran');
        $crawler = $this->client->request('GET', '/tickets/'.$id);

        $form = $crawler->selectButton('Poser une question')->form(['transition[comment]' => "  Quel modèle ?\r\n<b>Merci</b>  "]);
        $this->client->submit($form);

        $crawler = $this->client->followRedirect();
        $this->assertSame('waiting', $this->statusOf($id));
        $comment = $crawler->filter('ol.history > li')->last()->filter('.history-comment');
        // Le retour à la ligne est une vraie balise <br> ; text() les ramène à une espace.
        $this->assertSame('Quel modèle ? <b>Merci</b>', $comment->text());
        $this->assertSame("Quel modèle ?\n<b>Merci</b>", $this->connection()->fetchOne('SELECT comment FROM ticket_event WHERE ticket_id = ? ORDER BY occurred_at DESC LIMIT 1', [$id]));
        $this->assertStringNotContainsString('<b>Merci</b>', (string) $this->client->getResponse()->getContent());
    }

    public function testAZeroCommentIsAComment(): void
    {
        $this->logIn('chloe@example.com');
        $id = $this->ticketIdByTitle('Demande d\'un second écran');
        $crawler = $this->client->request('GET', '/tickets/'.$id);

        $this->client->submit($crawler->selectButton('Résoudre')->form(['transition[comment]' => '0']));

        $crawler = $this->client->followRedirect();
        $this->assertSame('resolved', $this->statusOf($id));
        $this->assertSame('0', trim($crawler->filter('ol.history .history-comment')->last()->text()));
    }

    public function testAForgedTransitionIsRefused(): void
    {
        // Alice ne voit aucun bouton « Prendre » ; elle envoie quand même la requête, avec un vrai jeton.
        $this->logIn('alice@example.com');
        $own = $this->ticketIdByTitle('Impossible de me connecter au VPN');
        $token = $this->transitionToken($own);
        $queued = $this->queuedCount();

        $this->client->request('POST', '/tickets/'.$own.'/take', ['transition' => ['comment' => '', '_token' => $token]]);

        $this->assertResponseRedirects('/tickets/'.$own, 303);
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash-error[role="alert"]', 'Vous ne pouvez pas traiter votre propre demande.');
        $this->assertSame('new', $this->statusOf($own));
        $this->assertSame(0, $this->eventCount($own));
        $this->assertSame($queued, $this->queuedCount());
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function forbiddenActions(): iterable
    {
        yield 'résoudre un ticket qu\'on ne suit pas' => ['david@example.com', 'Demande d\'un second écran', 'resolve', 'Seul l\'agent qui suit ce ticket peut faire cette action.'];
        yield 'répondre à la place du demandeur' => ['chloe@example.com', 'L\'imprimante du 2e étage n\'imprime plus', 'answer', 'Seul le demandeur peut faire cette action.'];
        yield 'clore un ticket non résolu' => ['alice@example.com', 'Demande d\'un second écran', 'close', 'Ce ticket est « En cours » : cette action n\'est plus possible.'];
        yield 'annuler un ticket pris' => ['alice@example.com', 'Demande d\'un second écran', 'cancel', 'Ce ticket est « En cours »'];
        // Chloé est agent : le voter l'autoriserait. Seule la règle du propre ticket de TicketGuard la refuse.
        yield 'prendre son propre ticket, agent' => ['chloe@example.com', 'Ticket ouvert par une agente', 'take', 'Vous ne pouvez pas traiter votre propre demande.', true];
    }

    #[DataProvider('forbiddenActions')]
    public function testAHandMadeRequestIsRefusedWithTheReason(string $email, string $title, string $transition, string $message, bool $createdByTheUser = false): void
    {
        $this->logIn($email);
        // Aucun ticket des données de démonstration n'est à la fois nouveau et ouvert par un agent : on le crée.
        $id = $createdByTheUser ? $this->createTicket($email, TicketStatus::New, title: $title) : $this->ticketIdByTitle($title);
        $before = $this->statusOf($id);
        $events = $this->eventCount($id);
        $token = $this->tokenFromAnyTicket($email);

        $this->client->request('POST', '/tickets/'.$id.'/'.$transition, ['transition' => ['comment' => 'Un commentaire', '_token' => $token]]);

        $this->assertResponseRedirects('/tickets/'.$id, 303);
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash-error', $message);
        $this->assertSame($before, $this->statusOf($id));
        $this->assertSame($events, $this->eventCount($id));
    }

    public function testSomeoneElsesTicketIs404ForGetAndPost(): void
    {
        $this->logIn('bob@example.com');
        $theirs = $this->ticketIdByTitle('Impossible de me connecter au VPN');
        $token = $this->tokenFromAnyTicket('bob@example.com');

        $this->client->request('GET', '/tickets/'.$theirs);
        $this->assertResponseStatusCodeSame(404);

        foreach (['cancel', 'take', 'explose'] as $transition) {
            $this->client->request('POST', '/tickets/'.$theirs.'/'.$transition, ['transition' => ['comment' => '', '_token' => $token]]);
            $this->assertResponseStatusCodeSame(404, $transition);
            $theirContent = (string) $this->client->getResponse()->getContent();

            // Un numéro qui n'existe pas : même réponse, rien ne révèle que le ticket existe.
            $this->client->request('POST', '/tickets/'.($theirs + 100000).'/'.$transition, ['transition' => ['comment' => '', '_token' => $token]]);
            $this->assertResponseStatusCodeSame(404, $transition);
            $this->assertSame($theirContent, (string) $this->client->getResponse()->getContent(), $transition);
        }
        $this->assertSame('new', $this->statusOf($theirs));
        $this->assertSame(0, $this->eventCount($theirs));
    }

    public function testAnUnknownTransitionIs404NotAServerError(): void
    {
        $this->logIn('chloe@example.com');
        $id = $this->ticketIdByTitle('Impossible de me connecter au VPN');
        $token = $this->transitionToken($id);

        foreach (['explose', 'TAKE', 'take-', 'tak%00e', '%ff', 'a_b'] as $transition) {
            $this->client->request('POST', '/tickets/'.$id.'/'.$transition, ['transition' => ['comment' => '', '_token' => $token]]);
            $this->assertResponseStatusCodeSame(404, $transition);
        }
        $this->assertSame('new', $this->statusOf($id));
    }

    public function testTheOrderOfTheChecksIsLoginThenTicketThenTransitionThenToken(): void
    {
        $theirs = $this->ticketIdByTitle('Impossible de me connecter au VPN');

        // 1. Connexion.
        $this->client->request('POST', '/tickets/'.$theirs.'/take');
        $this->assertResponseRedirects('/connexion');

        // 2. Ticket visible : 404 même avec un mauvais jeton.
        $this->logIn('bob@example.com');
        $this->client->request('POST', '/tickets/'.$theirs.'/take', ['transition' => ['_token' => 'faux']]);
        $this->assertResponseStatusCodeSame(404);

        // 3. Transition connue : 404 même avec un mauvais jeton.
        $this->logIn('chloe@example.com');
        $this->client->request('POST', '/tickets/'.$theirs.'/explose', ['transition' => ['_token' => 'faux']]);
        $this->assertResponseStatusCodeSame(404);

        // 4. Jeton : refus sans passer par TicketDesk.
        $this->client->request('POST', '/tickets/'.$theirs.'/take', ['transition' => ['_token' => 'faux']]);
        $this->assertResponseRedirects('/tickets/'.$theirs, 303);
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash-error', 'a expiré');
        $this->assertSame('new', $this->statusOf($theirs));
    }

    public function testTransitionIsPostOnlyAndNeedsCsrf(): void
    {
        $this->logIn('chloe@example.com');
        $id = $this->ticketIdByTitle('Impossible de me connecter au VPN');
        $token = $this->transitionToken($id);

        foreach (['GET', 'PUT', 'DELETE', 'PATCH'] as $method) {
            $this->client->request($method, '/tickets/'.$id.'/take');
            $this->assertResponseStatusCodeSame(405, $method);
        }

        $bodies = [
            'sans formulaire' => [],
            'sans jeton' => ['transition' => ['comment' => '']],
            'jeton faux' => ['transition' => ['comment' => '', '_token' => 'faux']],
            'jeton en tableau' => ['transition' => ['comment' => '', '_token' => ['x']]],
            'jeton vide' => ['transition' => ['comment' => '', '_token' => '']],
        ];
        foreach ($bodies as $name => $body) {
            $this->client->request('POST', '/tickets/'.$id.'/take', $body);
            $this->assertResponseRedirects('/tickets/'.$id, 303);
            $this->client->followRedirect();
            $this->assertSelectorExists('.flash-error', $name);
            $this->assertSame('new', $this->statusOf($id), $name);
            $this->assertSame(0, $this->eventCount($id), $name);
        }

        // Le même jeton valide, lui, passe.
        $this->client->request('POST', '/tickets/'.$id.'/take', ['transition' => ['comment' => '', '_token' => $token]]);
        $this->assertResponseRedirects('/tickets/'.$id, 303);
        $this->assertSame('open', $this->statusOf($id));
    }

    public function testRefusalRedirectsAndShowsTheReason(): void
    {
        // Chloé laisse sa page ouverte ; David prend le ticket entre-temps.
        $this->logIn('chloe@example.com');
        $id = $this->ticketIdByTitle('Impossible de me connecter au VPN');
        $crawler = $this->client->request('GET', '/tickets/'.$id);
        $form = $crawler->selectButton('Prendre le ticket')->form();
        $this->connection()->executeStatement("UPDATE ticket SET status = 'open', agent_id = (SELECT id FROM member WHERE email = 'david@example.com') WHERE id = ?", [$id]);
        $queued = $this->queuedCount();

        $this->client->submit($form);

        // Pas de page affichée dans la requête du refus : l'EntityManager est fermé.
        $this->assertResponseStatusCodeSame(303);
        $this->assertResponseRedirects('/tickets/'.$id, 303);
        $this->assertStringNotContainsString('<h1>', (string) $this->client->getResponse()->getContent(), 'Rien d\'autre que la redirection.');
        $crawler = $this->client->followRedirect();
        $this->assertResponseStatusCodeSame(200);
        $this->assertSelectorTextContains('.flash-error[role="alert"]', 'Ce ticket est « En cours » : cette action n\'est plus possible.');
        $this->assertSame('open', $this->statusOf($id));
        $this->assertSame(0, $this->eventCount($id));
        $this->assertSame($queued, $this->queuedCount());
        $this->assertStringContainsString('David Moreau', $crawler->filter('.ticket-summary')->text());
    }

    /**
     * Le même formulaire envoyé deux fois, l'un après l'autre : le scénario de la page restée ouverte, pas deux envois
     * simultanés. La vraie simultanéité est prouvée par TicketDeskConcurrencyTest (deux processus) et par
     * tests/verifier-tickets.sh (dix sessions).
     */
    public function testDoubleSubmitWritesOnce(): void
    {
        $this->logIn('chloe@example.com');
        $id = $this->ticketIdByTitle('Impossible de me connecter au VPN');
        $crawler = $this->client->request('GET', '/tickets/'.$id);
        $form = $crawler->selectButton('Prendre le ticket')->form();

        $this->client->submit($form);
        $this->client->followRedirect();
        $this->client->submit($form);
        $this->assertResponseRedirects('/tickets/'.$id, 303);
        $this->client->followRedirect();

        $this->assertSelectorTextContains('.flash-error', 'Ce ticket est « En cours » : cette action n\'est plus possible.');
        $this->assertSame(1, $this->eventCount($id), 'Une seule ligne d\'historique.');
        $this->assertSame(1, $this->queuedCount(), 'Un seul message.');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badComments(): iterable
    {
        yield 'absent' => ['', 'Un commentaire est obligatoire pour cette action.'];
        yield 'espaces seulement' => ["  \r\n \u{00A0}\u{3000} ", 'Un commentaire est obligatoire pour cette action.'];
        yield 'caractères invisibles seulement' => ["\u{200B}\u{FEFF}\u{3164}\u{2800}", 'Un commentaire est obligatoire pour cette action.'];
        yield 'trop long' => [str_repeat('a', 2001), 'Le commentaire dépasse 2 000 caractères.'];
        yield 'octet NUL' => ["avant\0après", 'Le commentaire contient des caractères non autorisés.'];
        yield 'UTF-8 invalide' => ["caf\xE9 \xFF", 'Le commentaire contient des caractères non autorisés.'];
    }

    #[DataProvider('badComments')]
    public function testABadCommentIsRefusedCleanly(string $comment, string $message): void
    {
        $this->logIn('chloe@example.com');
        $id = $this->ticketIdByTitle('Demande d\'un second écran');
        $token = $this->transitionToken($id);
        $events = $this->eventCount($id);

        $this->client->request('POST', '/tickets/'.$id.'/resolve', ['transition' => ['comment' => $comment, '_token' => $token]]);

        $this->assertResponseRedirects('/tickets/'.$id, 303);
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-error', $message);
        $this->assertSame('open', $this->statusOf($id));
        $this->assertSame($events, $this->eventCount($id));
    }

    public function testACommentOfExactlyTheLimitPassesAndCountsLineBreaksOnce(): void
    {
        $this->logIn('chloe@example.com');
        $id = $this->ticketIdByTitle('Demande d\'un second écran');
        $token = $this->transitionToken($id);
        // 1 998 caractères, un saut de ligne « \r\n » et un dernier : 2 000 caractères pour le navigateur, 2 002 octets.
        $comment = str_repeat('a', 1998)."\r\n".'b';

        $this->client->request('POST', '/tickets/'.$id.'/resolve', ['transition' => ['comment' => $comment, '_token' => $token]]);

        $this->assertResponseRedirects('/tickets/'.$id, 303);
        $this->assertSame('resolved', $this->statusOf($id));
    }

    public function testAnArrayCommentIsNotAServerError(): void
    {
        $this->logIn('chloe@example.com');
        $id = $this->ticketIdByTitle('Demande d\'un second écran');
        $token = $this->transitionToken($id);

        $this->client->request('POST', '/tickets/'.$id.'/resolve', ['transition' => ['comment' => ['x'], '_token' => $token]]);

        $this->assertResponseRedirects('/tickets/'.$id, 303);
        $this->client->followRedirect();
        $this->assertSelectorExists('.flash-error');
        $this->assertSame('open', $this->statusOf($id));
    }

    public function testTheRequesterAnswersAndReopens(): void
    {
        $this->logIn('bob@example.com');
        $waiting = $this->ticketIdByTitle('L\'imprimante du 2e étage n\'imprime plus');
        $crawler = $this->client->request('GET', '/tickets/'.$waiting);
        $this->client->submit($crawler->selectButton('Répondre')->form(['transition[comment]' => 'Erreur 49.4C02']));
        $this->client->followRedirect();
        $this->assertSame('open', $this->statusOf($waiting));

        $resolved = $this->ticketIdByTitle('Accès au dossier partagé Comptabilité');
        $crawler = $this->client->request('GET', '/tickets/'.$resolved);
        $this->client->submit($crawler->selectButton('Clore le ticket')->form());
        $crawler = $this->client->followRedirect();
        $this->assertSame('closed', $this->statusOf($resolved));
        $this->assertSelectorTextContains('.ticket-summary', 'Clos');
        $this->assertSame([], $this->actionButtons($crawler));
    }

    public function testTheAgentResumesAWaitingTicketWithoutAnAnswer(): void
    {
        $this->logIn('chloe@example.com');
        $id = $this->ticketIdByTitle('L\'imprimante du 2e étage n\'imprime plus');
        $crawler = $this->client->request('GET', '/tickets/'.$id);
        $queued = $this->queuedCount();

        // Le commentaire est obligatoire : sans lui, rien n'est écrit.
        $this->client->submit($crawler->selectButton('Reprendre sans réponse')->form(['transition[comment]' => ' ']));
        $crawler = $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash-error', 'Un commentaire est obligatoire pour cette action.');
        $this->assertSame('waiting', $this->statusOf($id));

        $this->client->submit($crawler->selectButton('Reprendre sans réponse')->form(['transition[comment]' => 'Sans réponse depuis trois jours : je reprends avec le modèle standard.']));

        $this->assertResponseRedirects('/tickets/'.$id, 303);
        $crawler = $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash-success', 'En cours');
        $this->assertSame('open', $this->statusOf($id));
        $this->assertSelectorTextContains('.ticket-summary', 'Chloé Durand');
        $this->assertSame(['Poser une question', 'Résoudre'], $this->actionButtons($crawler), 'Le ticket est « En cours » : l\'agent peut le résoudre.');
        $this->assertStringContainsString('Reprise sans réponse', $crawler->filter('ol.history > li')->last()->text());
        $this->assertSame($queued + 1, $this->queuedCount(), 'Un seul message : le demandeur.');
    }

    public function testTheRequesterCannotResumeByHand(): void
    {
        // Un POST envoyé à la main avec un jeton valide : le droit est vérifié côté serveur.
        $this->logIn('bob@example.com');
        $id = $this->ticketIdByTitle('L\'imprimante du 2e étage n\'imprime plus');
        $token = $this->transitionToken($id);
        $events = $this->eventCount($id);

        $this->client->request('POST', '/tickets/'.$id.'/resume', ['transition' => ['comment' => 'Je reprends.', '_token' => $token]]);

        $this->assertResponseRedirects('/tickets/'.$id, 303);
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash-error', 'Vous ne pouvez pas traiter votre propre demande.');
        $this->assertSame('waiting', $this->statusOf($id));
        $this->assertSame($events, $this->eventCount($id));
    }

    public function testEveryTransitionOfTheWorkflowHasAButton(): void
    {
        $workflow = static::getContainer()->get(TicketWorkflow::class);
        $names = array_unique(array_map(static fn (Transition $t) => $t->getName(), $workflow->getDefinition()->getTransitions()));

        $this->assertEqualsCanonicalizing($names, array_keys(TicketController::ACTION_LABELS));
    }

    private function tokenFromAnyTicket(string $email): string
    {
        // Une page où ce membre a une action : l'agent prend un ticket d'Alice, un membre annule le sien.
        $requester = \in_array($email, ['chloe@example.com', 'david@example.com', 'emma@example.com'], true) ? 'alice@example.com' : $email;
        $id = $this->createTicket($requester, TicketStatus::New, title: 'Jeton '.$email);

        return $this->transitionToken($id);
    }
}
