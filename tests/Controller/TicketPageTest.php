<?php

namespace App\Tests\Controller;

use App\Tests\Support\TicketWebTestCase;
use App\Ticket\TicketDesk;
use App\Ticket\TicketStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

class TicketPageTest extends TicketWebTestCase
{
    public function testThePageShowsTheStateInFullWordsTheAgentAndTheHistoryInOrder(): void
    {
        $this->logIn('bob@example.com');
        $id = $this->ticketIdByTitle('L\'imprimante du 2e étage n\'imprime plus');

        $crawler = $this->client->request('GET', '/tickets/'.$id);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame('h1', 'L\'imprimante du 2e étage n\'imprime plus');
        $this->assertSelectorTextContains('.ticket-summary', 'En attente');
        $this->assertSelectorTextContains('.ticket-summary', 'Chloé Durand');
        $this->assertSelectorTextContains('.ticket-summary', 'Bob Lefèvre');
        $this->assertSelectorTextContains('.ticket-description', 'Le voyant orange clignote.');

        $entries = $crawler->filter('ol.history > li');
        $this->assertCount(2, $entries);
        // Créé le 16/12/2026 à 09:00 UTC : première ligne à 11:00 UTC, soit 12:00 à Paris ; seconde à 13:00 UTC, soit 14:00.
        $this->assertSame('16/12/2026 à 12:00', trim($entries->eq(0)->filter('time')->text()));
        $this->assertSame('2026-12-16T11:00:00+00:00', $entries->eq(0)->filter('time')->attr('datetime'));
        $this->assertStringContainsString('Chloé Durand', $entries->eq(0)->text());
        $this->assertStringContainsString('Nouveau', $entries->eq(0)->text());
        $this->assertStringContainsString('En cours', $entries->eq(0)->text());
        $this->assertSame('16/12/2026 à 14:00', trim($entries->eq(1)->filter('time')->text()));
        $this->assertStringContainsString('En cours', $entries->eq(1)->text());
        $this->assertStringContainsString('En attente', $entries->eq(1)->text());
        $this->assertStringContainsString('Quel message affiche l\'écran de l\'imprimante ?', $entries->eq(1)->text());
        $this->assertCount(0, $entries->eq(0)->filter('.history-comment'));
    }

    public function testATicketWithoutHistoryOrAgentSaysSo(): void
    {
        $this->logIn('alice@example.com');
        $id = $this->ticketIdByTitle('Impossible de me connecter au VPN');

        $this->client->request('GET', '/tickets/'.$id);

        $this->assertSelectorTextContains('.ticket-summary', 'Pas encore d\'agent');
        $this->assertSelectorTextContains('main', 'Aucun changement pour le moment');
        $this->assertSelectorNotExists('ol.history');
    }

    public function testHistoryIsEscapedKeepsLineBreaksAndShowsAZero(): void
    {
        $id = $this->createTicket('alice@example.com', TicketStatus::Open, 'chloe@example.com', '<b>Titre</b>', "Ligne un <i>gras</i>\nLigne deux");
        $this->insertEvent($id, 'chloe@example.com', 'ask', 'open', 'waiting', "<script>alert('x')</script>\nSeconde ligne & suite", '2027-01-03 10:00:00');
        $this->insertEvent($id, 'alice@example.com', 'answer', 'waiting', 'open', '0', '2027-01-03 11:00:00');
        $this->insertEvent($id, 'chloe@example.com', 'ask', 'open', 'waiting', null, '2027-01-03 12:00:00');
        $this->logIn('alice@example.com');

        $crawler = $this->client->request('GET', '/tickets/'.$id);

        $html = (string) $this->client->getResponse()->getContent();
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringNotContainsString('<b>Titre</b>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(&#039;x&#039;)&lt;/script&gt;<br />', $html);
        $this->assertStringContainsString('Ligne un &lt;i&gt;gras&lt;/i&gt;<br />', $html);
        $entries = $crawler->filter('ol.history > li');
        $this->assertCount(3, $entries);
        $this->assertStringContainsString('Seconde ligne & suite', $entries->eq(0)->filter('.history-comment')->text());
        // « 0 » est un vrai commentaire.
        $this->assertCount(1, $entries->eq(1)->filter('.history-comment'));
        $this->assertSame('0', trim($entries->eq(1)->filter('.history-comment')->text()));
        // Pas de commentaire : pas de bloc.
        $this->assertCount(0, $entries->eq(2)->filter('.history-comment'));
    }

    public function testHistoryFollowsTheTimeNotTheInsertionOrder(): void
    {
        $id = $this->createTicket('alice@example.com', TicketStatus::Open, 'chloe@example.com');
        $this->insertEvent($id, 'alice@example.com', 'answer', 'waiting', 'open', 'Deuxième', '2027-01-03 11:00:00');
        $this->insertEvent($id, 'chloe@example.com', 'ask', 'open', 'waiting', 'Première', '2027-01-03 10:00:00');
        $this->logIn('alice@example.com');

        $crawler = $this->client->request('GET', '/tickets/'.$id);

        $comments = $crawler->filter('ol.history .history-comment')->each(static fn (Crawler $c) => trim($c->text()));
        $this->assertSame(['Première', 'Deuxième'], $comments);
    }

    public function testSomeoneElsesTicketIs404WhateverItsState(): void
    {
        $this->logIn('bob@example.com');
        // Un ticket d'Alice, et un numéro qui n'existe pas : même réponse.
        $this->client->request('GET', '/tickets/'.$this->ticketIdByTitle('Impossible de me connecter au VPN'));
        $this->assertResponseStatusCodeSame(404);
        $this->assertSelectorNotExists('.ticket-summary');
        $theirs = (string) $this->client->getResponse()->getContent();

        $this->client->request('GET', '/tickets/'.($this->ticketIdByTitle('Impossible de me connecter au VPN') + 100000));
        $this->assertResponseStatusCodeSame(404);
        $this->assertSame($theirs, (string) $this->client->getResponse()->getContent());
    }

    public function testDatesInSummerAreShownAtParisTimeUtcPlusTwo(): void
    {
        $id = $this->createTicket('alice@example.com', TicketStatus::Open, 'chloe@example.com');
        $this->insertEvent($id, 'chloe@example.com', 'take', 'new', 'open', null, '2027-07-10 08:30:00');
        $this->logIn('alice@example.com');

        $crawler = $this->client->request('GET', '/tickets/'.$id);

        $time = $crawler->filter('ol.history > li time');
        $this->assertSame('10/07/2027 à 10:30', trim($time->text()));
        $this->assertSame('2027-07-10T08:30:00+00:00', $time->attr('datetime'));
        // Le ticket a été ouvert le 03/01/2027 à 09:00 UTC : l'heure d'hiver, UTC+1.
        $this->assertSelectorTextContains('.ticket-summary', '03/01/2027 à 10:00');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidIds(): iterable
    {
        yield 'zéro' => ['0'];
        yield 'au-delà de 2147483647' => ['2147483648'];
        yield 'plus grand qu\'un entier' => ['99999999999999999999'];
        yield 'PHP_INT_MAX' => [(string) \PHP_INT_MAX];
        yield 'non numérique' => ['abc'];
        yield 'négatif' => ['-1'];
        yield 'décimal' => ['1.5'];
    }

    #[DataProvider('invalidIds')]
    public function testAnInvalidNumberIs404(string $id): void
    {
        $this->logIn('emma@example.com');

        $this->client->request('GET', '/tickets/'.$id);

        $this->assertResponseStatusCodeSame(404, $id);
        // Une adresse qui ne correspond à aucune route : 404, jamais 405.
        $this->client->request('POST', '/tickets/'.$id.'/take');
        $this->assertResponseStatusCodeSame(404, $id);
    }

    public function testTheLargestIntegerIdIs404NotAServerError(): void
    {
        $this->logIn('emma@example.com');

        $this->client->request('GET', '/tickets/2147483647');

        $this->assertResponseStatusCodeSame(404);
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function buttons(): iterable
    {
        yield 'agent, ticket nouveau' => ['chloe@example.com', 'Impossible de me connecter au VPN', ['Prendre le ticket']];
        yield 'responsable, ticket nouveau' => ['emma@example.com', 'Impossible de me connecter au VPN', ['Prendre le ticket']];
        yield 'demandeur, ticket nouveau' => ['alice@example.com', 'Impossible de me connecter au VPN', ['Annuler la demande']];
        yield 'agent du ticket, en cours' => ['chloe@example.com', 'Demande d\'un second écran', ['Poser une question', 'Résoudre']];
        yield 'responsable, en cours' => ['emma@example.com', 'Demande d\'un second écran', ['Poser une question', 'Résoudre']];
        yield 'autre agent, en cours' => ['david@example.com', 'Demande d\'un second écran', []];
        yield 'demandeur, en cours' => ['alice@example.com', 'Demande d\'un second écran', []];
        yield 'demandeur, en attente' => ['bob@example.com', 'L\'imprimante du 2e étage n\'imprime plus', ['Répondre']];
        yield 'agent du ticket, en attente' => ['chloe@example.com', 'L\'imprimante du 2e étage n\'imprime plus', ['Reprendre sans réponse']];
        yield 'responsable, en attente' => ['emma@example.com', 'L\'imprimante du 2e étage n\'imprime plus', ['Reprendre sans réponse']];
        yield 'autre agent, en attente' => ['david@example.com', 'L\'imprimante du 2e étage n\'imprime plus', []];
        yield 'demandeur, résolu' => ['bob@example.com', 'Accès au dossier partagé Comptabilité', ['Rouvrir le ticket', 'Clore le ticket']];
        yield 'responsable, résolu' => ['emma@example.com', 'Accès au dossier partagé Comptabilité', ['Clore le ticket']];
        yield 'agent, résolu' => ['david@example.com', 'Accès au dossier partagé Comptabilité', []];
        yield 'demandeur, clos' => ['alice@example.com', 'Mot de passe de la messagerie oublié', []];
        yield 'responsable, clos' => ['emma@example.com', 'Mot de passe de la messagerie oublié', []];
        yield 'demandeur, annulé' => ['bob@example.com', 'Commande d\'un clavier', []];
        yield 'agent qui est le demandeur' => ['chloe@example.com', 'Renouvellement du badge d\'accès', []];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('buttons')]
    public function testOnlyAllowedButtonsAreShown(string $email, string $title, array $expected): void
    {
        $this->logIn($email);

        $crawler = $this->client->request('GET', '/tickets/'.$this->ticketIdByTitle($title));

        $this->assertResponseIsSuccessful();
        $this->assertSame($expected, $this->actionButtons($crawler));
        if ([] === $expected) {
            $this->assertSelectorNotExists('form.transition');
            $this->assertSelectorTextContains('main', 'Aucune action possible');
        }
    }

    /**
     * « Répondre » est celui du demandeur, « Reprendre sans réponse » celui de l'agent : jamais les deux à la même personne,
     * même quand le demandeur est un responsable ou un agent.
     *
     * @return iterable<string, array{string, string, ?string, list<string>}>
     */
    public static function waitingTickets(): iterable
    {
        yield 'le demandeur' => ['bob@example.com', 'bob@example.com', 'chloe@example.com', ['Répondre']];
        yield 'l\'agent du ticket' => ['chloe@example.com', 'bob@example.com', 'chloe@example.com', ['Reprendre sans réponse']];
        yield 'un responsable' => ['emma@example.com', 'bob@example.com', 'chloe@example.com', ['Reprendre sans réponse']];
        yield 'un responsable qui est le demandeur' => ['emma@example.com', 'emma@example.com', 'chloe@example.com', ['Répondre']];
        yield 'un agent qui est le demandeur' => ['chloe@example.com', 'chloe@example.com', 'david@example.com', ['Répondre']];
        yield 'un responsable qui est l\'agent du ticket' => ['emma@example.com', 'bob@example.com', 'emma@example.com', ['Reprendre sans réponse']];
        yield 'un autre agent' => ['david@example.com', 'bob@example.com', 'chloe@example.com', []];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('waitingTickets')]
    public function testAnsweringAndResumingAreNeverOfferedToTheSamePerson(string $viewer, string $requester, string $agent, array $expected): void
    {
        $id = $this->createTicket($requester, TicketStatus::Waiting, $agent);
        $this->logIn($viewer);

        $crawler = $this->client->request('GET', '/tickets/'.$id);

        $buttons = $this->actionButtons($crawler);
        $this->assertSame($expected, $buttons);
        $this->assertLessThan(2, \count(array_intersect($buttons, ['Répondre', 'Reprendre sans réponse'])));
        if (['Reprendre sans réponse'] === $expected) {
            $this->assertSelectorTextContains('.help', 'Commentaire obligatoire pour : Reprendre sans réponse.');
        }
    }

    public function testTheHistoryTellsAnAnswerFromAResumeWithoutAnAnswer(): void
    {
        // Même départ, même arrivée : seule l'action les distingue.
        $id = $this->createTicket('alice@example.com', TicketStatus::Open, 'chloe@example.com');
        $this->insertEvent($id, 'alice@example.com', 'answer', 'waiting', 'open', 'Voici la réponse.', '2027-01-03 10:00:00');
        $this->insertEvent($id, 'chloe@example.com', 'resume', 'waiting', 'open', 'Sans nouvelles, je reprends.', '2027-01-03 11:00:00');
        $this->logIn('alice@example.com');

        $crawler = $this->client->request('GET', '/tickets/'.$id);

        $entries = $crawler->filter('ol.history > li');
        $this->assertCount(2, $entries);
        $this->assertStringContainsString('Réponse du demandeur', $entries->eq(0)->filter('.history-meta')->text());
        $this->assertStringContainsString('Reprise sans réponse', $entries->eq(1)->filter('.history-meta')->text());
        $this->assertStringNotContainsString('Reprise sans réponse', $entries->eq(0)->text());
        $this->assertStringNotContainsString('Réponse du demandeur', $entries->eq(1)->text());
    }

    public function testTheRuleOfTheOwnTicketBeatsTheRole(): void
    {
        // Un responsable qui a ouvert un ticket nouveau ne le prend pas, il peut seulement l'annuler.
        $own = $this->createTicket('emma@example.com');
        $this->logIn('emma@example.com');

        $crawler = $this->client->request('GET', '/tickets/'.$own);

        $this->assertSame(['Annuler la demande'], $this->actionButtons($crawler));
    }

    public function testTheCommentFieldIsLabelledAndOnlyShownWhenUseful(): void
    {
        $this->logIn('chloe@example.com');

        $crawler = $this->client->request('GET', '/tickets/'.$this->ticketIdByTitle('Demande d\'un second écran'));
        $this->assertSame('Commentaire', trim($crawler->filter('label[for="transition_comment"]')->text()));
        // La même valeur pour le navigateur, pour le texte d'aide et pour le contrôle du serveur.
        $this->assertSelectorExists('textarea#transition_comment[maxlength="'.TicketDesk::COMMENT_MAX_LENGTH.'"]');
        $this->assertSelectorTextContains('#transition_comment_help', '2 000 caractères au maximum');
        $this->assertSelectorTextContains('#transition_comment_help', 'obligatoire');
        $this->assertSame('transition_comment_help', $crawler->filter('textarea#transition_comment')->attr('aria-describedby'));
        $this->assertSelectorExists('form.transition[method="post"]');

        // Prendre un ticket ne demande aucun commentaire : pas de zone de texte.
        $crawler = $this->client->request('GET', '/tickets/'.$this->ticketIdByTitle('Impossible de me connecter au VPN'));
        $this->assertSelectorNotExists('textarea');
        $this->assertCount(1, $crawler->filter('form.transition button'));
    }

    public function testEveryPageHasOneTitleAndTheNavigationOffersTheList(): void
    {
        $this->logIn('alice@example.com');

        foreach (['/tickets', '/tickets/nouveau', '/tickets/'.$this->ticketIdByTitle('Impossible de me connecter au VPN')] as $path) {
            $crawler = $this->client->request('GET', $path);
            $this->assertCount(1, $crawler->filter('h1'), $path);
            $this->assertNotSame('', trim($crawler->filter('title')->text()), $path);
            $this->assertSame('/tickets', $crawler->filter('header nav a')->first()->attr('href'), $path);
        }
    }

    private function insertEvent(int $ticketId, string $actor, string $transition, string $from, string $to, ?string $comment, string $at): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO ticket_event (id, ticket_id, actor_id, transition, from_status, to_status, comment, occurred_at) VALUES (?, ?, (SELECT id FROM member WHERE email = ?), ?, ?, ?, ?, ?)',
            [(string) Uuid::v7(), $ticketId, $actor, $transition, $from, $to, $comment, $at],
        );
    }
}
