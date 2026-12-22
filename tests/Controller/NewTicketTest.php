<?php

namespace App\Tests\Controller;

use App\Tests\Support\TicketWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class NewTicketTest extends TicketWebTestCase
{
    public function testTheFormIsLabelled(): void
    {
        $this->logIn('alice@example.com');

        $crawler = $this->client->request('GET', '/tickets/nouveau');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame('h1', 'Nouveau ticket');
        $this->assertSame('Titre', trim($crawler->filter('label[for="ticket_title"]')->text()));
        $this->assertSame('Description', trim($crawler->filter('label[for="ticket_description"]')->text()));
        $this->assertSelectorExists('input#ticket_title[maxlength="120"][required]');
        $this->assertSelectorExists('textarea#ticket_description[maxlength="5000"][required]');
        $this->assertSelectorExists('form[method="post"] button[type="submit"]');
    }

    public function testAMemberOpensATicket(): void
    {
        $this->logIn('alice@example.com');
        $crawler = $this->client->request('GET', '/tickets/nouveau');

        $this->client->submit($crawler->selectButton('Envoyer la demande')->form([
            'ticket[title]' => '  Souris en panne  ',
            'ticket[description]' => "Elle ne répond plus.\r\nPiles neuves : sans effet.",
        ]));

        $this->assertResponseStatusCodeSame(303);
        $crawler = $this->client->followRedirect();
        $id = (int) $this->connection()->fetchOne("SELECT id FROM ticket WHERE title = 'Souris en panne'");
        $this->assertGreaterThan(0, $id);
        $this->assertSelectorTextSame('h1', 'Souris en panne');
        $this->assertSelectorTextContains('.flash-success[role="status"]', 'Votre demande a été enregistrée.');
        $this->assertSelectorTextContains('.ticket-summary', 'Nouveau');
        $this->assertSame('new', $this->statusOf($id));
        $this->assertSame("Elle ne répond plus.\nPiles neuves : sans effet.", $this->connection()->fetchOne('SELECT description FROM ticket WHERE id = ?', [$id]));
        $this->assertSame('alice@example.com', $this->connection()->fetchOne('SELECT m.email FROM ticket t JOIN member m ON m.id = t.requester_id WHERE t.id = ?', [$id]));
        $this->assertSame(['Annuler la demande'], $this->actionButtons($crawler));
    }

    public function testAnAgentCanAlsoOpenATicketAndItIsTheirs(): void
    {
        $this->logIn('chloe@example.com');
        $crawler = $this->client->request('GET', '/tickets/nouveau');

        $this->client->submit($crawler->selectButton('Envoyer la demande')->form(['ticket[title]' => 'Casque audio', 'ticket[description]' => 'Il grésille.']));

        $crawler = $this->client->followRedirect();
        // Un agent ne prend pas son propre ticket.
        $this->assertSame(['Annuler la demande'], $this->actionButtons($crawler));
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function invalidData(): iterable
    {
        yield 'titre vide' => ['title', '', 'Une description', 'obligatoire'];
        yield 'titre d\'espaces' => ['title', "  \u{00A0}  ", 'Une description', 'obligatoire'];
        yield 'titre de caractères invisibles' => ['title', "\u{200B}\u{200D}\u{2060}\u{FEFF}", 'Une description', 'obligatoire'];
        yield 'titre de lettres vides' => ['title', "\u{3164}\u{2800}\u{115F}\u{FFA0}", 'Une description', 'obligatoire'];
        yield 'titre de 121 caractères' => ['title', str_repeat('é', 121), 'Une description', '120 caractères'];
        yield 'titre avec octet NUL' => ['title', "Titre\0piège", 'Une description', 'caractères non autorisés'];
        yield 'titre en UTF-8 invalide' => ['title', "Titre \xFF\xFE", 'Une description', 'caractères non autorisés'];
        yield 'titre sur deux lignes' => ['title', "Ligne un\nLigne deux", 'Une description', 'une seule ligne'];
        yield 'description vide' => ['description', 'Un titre', '', 'obligatoire'];
        yield 'description de caractères invisibles' => ['description', 'Un titre', " \u{200B}\u{200D}\u{2060}\u{FEFF}\u{00A0}", 'obligatoire'];
        yield 'description de lettres vides' => ['description', 'Un titre', "\u{3164}\u{2800}", 'obligatoire'];
        yield 'description trop longue' => ['description', 'Un titre', str_repeat('a', 5001), '5 000 caractères'];
        yield 'description longue à cause des retours à la ligne' => ['description', 'Un titre', str_repeat("a\r\n", 2500).'b', '5 000 caractères'];
        yield 'description avec octet NUL' => ['description', 'Un titre', "avant\0après", 'caractères non autorisés'];
        yield 'description en UTF-8 invalide' => ['description', 'Un titre', "caf\xE9", 'caractères non autorisés'];
    }

    #[DataProvider('invalidData')]
    public function testInvalidDataIsRefusedWithAMessageLinkedToTheField(string $field, string $title, string $description, string $message): void
    {
        $this->logIn('alice@example.com');
        $crawler = $this->client->request('GET', '/tickets/nouveau');
        $before = (int) $this->connection()->fetchOne('SELECT count(*) FROM ticket');
        $token = $crawler->filter('input[name="ticket[_token]"]')->attr('value');

        $crawler = $this->client->request('POST', '/tickets/nouveau', ['ticket' => ['title' => $title, 'description' => $description, '_token' => $token]]);

        $this->assertResponseStatusCodeSame(422);
        $error = $crawler->filter('#ticket_'.$field.'_error');
        $this->assertCount(1, $error, 'Un message d\'erreur relié au champ.');
        $this->assertStringContainsString($message, $error->text());
        $this->assertSame('ticket_'.$field.'_error', $crawler->filter('#ticket_'.$field)->attr('aria-describedby'));
        $this->assertSame('true', $crawler->filter('#ticket_'.$field)->attr('aria-invalid'));
        $this->assertSelectorExists('.form-errors[role="alert"]');
        $this->assertSame($before, (int) $this->connection()->fetchOne('SELECT count(*) FROM ticket'));
    }

    public function testTheLimitsThemselvesAreAccepted(): void
    {
        $this->logIn('alice@example.com');
        $crawler = $this->client->request('GET', '/tickets/nouveau');
        $token = $crawler->filter('input[name="ticket[_token]"]')->attr('value');
        // 120 caractères de deux octets ; 5 000 caractères dont des retours à la ligne « \r\n » comptés pour un.
        $title = str_repeat('é', 120);
        $description = str_repeat("a\r\n", 2499).'bb';

        $this->client->request('POST', '/tickets/nouveau', ['ticket' => ['title' => $title, 'description' => $description, '_token' => $token]]);

        $this->assertResponseStatusCodeSame(303);
        $this->assertSame(1, (int) $this->connection()->fetchOne('SELECT count(*) FROM ticket WHERE title = ?', [$title]));
    }

    public function testTheFormNeedsItsToken(): void
    {
        $this->logIn('alice@example.com');

        $crawler = $this->client->request('POST', '/tickets/nouveau', ['ticket' => ['title' => 'Sans jeton', 'description' => 'Rien']]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('.form-errors', 'jeton CSRF');
        $this->assertSame(0, (int) $this->connection()->fetchOne("SELECT count(*) FROM ticket WHERE title = 'Sans jeton'"));
        $this->assertCount(1, $crawler->filter('h1'));
    }

    public function testTheFormIsNotAServerErrorWithArraysOrNoBody(): void
    {
        $this->logIn('alice@example.com');

        $this->client->request('POST', '/tickets/nouveau', ['ticket' => ['title' => ['x'], 'description' => ['y'], '_token' => ['z']]]);
        $this->assertResponseStatusCodeSame(422);
        $this->client->request('POST', '/tickets/nouveau');
        $this->assertResponseStatusCodeSame(200);
        $this->client->request('DELETE', '/tickets/nouveau');
        $this->assertResponseStatusCodeSame(405);
    }
}
