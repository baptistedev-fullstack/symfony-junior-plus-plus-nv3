<?php

namespace App\Tests\Controller;

use App\Tests\Support\QueryCounter;
use App\Tests\Support\TicketWebTestCase;
use App\Ticket\TicketStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;

class TicketListTest extends TicketWebTestCase
{
    private const array ALICE_TITLES = [
        'Wi-Fi instable en salle de réunion',
        'Installation de Docker sur mon poste',
        'Mot de passe de la messagerie oublié',
        'Demande d\'un second écran',
        'Impossible de me connecter au VPN',
    ];

    public function testAMemberSeesOnlyHisOwnTicketsNewestFirst(): void
    {
        $this->logIn('alice@example.com');

        $crawler = $this->client->request('GET', '/tickets');

        $this->assertResponseIsSuccessful();
        $this->assertSame(self::ALICE_TITLES, $this->titles($crawler));
    }

    public function testAnAgentAndAManagerSeeEveryTicket(): void
    {
        foreach (['chloe@example.com', 'emma@example.com'] as $email) {
            $this->logIn($email);
            $crawler = $this->client->request('GET', '/tickets');

            $this->assertResponseIsSuccessful();
            $this->assertCount(11, $this->titles($crawler), $email);
        }
    }

    public function testTheListIsFilteredByStatus(): void
    {
        $this->logIn('chloe@example.com');

        $crawler = $this->client->request('GET', '/tickets?etat=new');

        $this->assertSame(['Question sur le forfait mobile', 'Impossible de me connecter au VPN'], $this->titles($crawler));
        // Le tri par état reste dans la vue de chacun.
        $this->logIn('alice@example.com');
        $crawler = $this->client->request('GET', '/tickets?etat=new');
        $this->assertSame(['Impossible de me connecter au VPN'], $this->titles($crawler));
    }

    public function testStatusIsWrittenInFullWordsWithTheAgent(): void
    {
        $this->logIn('alice@example.com');

        $crawler = $this->client->request('GET', '/tickets');

        $row = $crawler->filter('li.ticket')->reduce(static fn (Crawler $li) => str_contains($li->text(), 'Installation de Docker'));
        $this->assertCount(1, $row);
        $this->assertStringContainsString('En cours', $row->text());
        $this->assertStringContainsString('Chloé Durand', $row->text());
        $this->assertStringContainsString('Alice Martin', $row->text());
        // Heure de Paris : créé le 20/12/2026 à 09:00 UTC, soit 10:00 à Paris.
        $this->assertStringContainsString('20/12/2026 à 10:00', $row->text());
        $unassigned = $crawler->filter('li.ticket')->reduce(static fn (Crawler $li) => str_contains($li->text(), 'Impossible de me connecter'));
        $this->assertStringContainsString('Nouveau', $unassigned->text());
        $this->assertStringContainsString('Pas encore d\'agent', $unassigned->text());
    }

    public function testTheFilterFormIsLabelledAndKeepsTheChoice(): void
    {
        $this->logIn('alice@example.com');

        $crawler = $this->client->request('GET', '/tickets?etat=open');

        $this->assertSame('État', trim($crawler->filter('label[for="etat"]')->text()));
        $this->assertSame('open', $crawler->filter('select#etat option[selected]')->attr('value'));
        $this->assertCount(7, $crawler->filter('select#etat option'));
        $this->assertSelectorTextSame('h1', 'Tickets');
    }

    public function testAnEmptyFirstPageIsAnAnswerNotAnError(): void
    {
        $this->logIn('alice@example.com');

        $this->client->request('GET', '/tickets?etat=cancelled');

        $this->assertResponseStatusCodeSame(200);
        $this->assertSelectorTextContains('main', 'Aucun ticket');
        $this->assertSelectorNotExists('li.ticket');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidQueries(): iterable
    {
        yield 'état inconnu' => ['etat=inexistant'];
        yield 'état en majuscules' => ['etat=NEW'];
        yield 'état en tableau' => ['etat[]=new'];
        yield 'état en tableau associatif' => ['etat[a]=new'];
        yield 'page en tableau' => ['page[]=1'];
        yield 'page zéro' => ['page=0'];
        yield 'page négative' => ['page=-1'];
        yield 'page non numérique' => ['page=abc'];
        yield 'page décimale' => ['page=1.5'];
        yield 'page vide' => ['page='];
        yield 'page avec espace' => ['page=%201'];
        yield 'page énorme' => ['page='.\PHP_INT_MAX];
        yield 'page plus grande qu\'un entier' => ['page=99999999999999999999'];
        yield 'page au-delà de la dernière' => ['page=2'];
    }

    #[DataProvider('invalidQueries')]
    public function testAnInvalidParameterIsNeverAServerError(string $query): void
    {
        $this->logIn('alice@example.com');

        $this->client->request('GET', '/tickets?'.$query);

        $this->assertContains($this->client->getResponse()->getStatusCode(), [400, 404], $query);
    }

    public function testAnOctetNulInTheFilterIsNotAServerError(): void
    {
        $this->logIn('alice@example.com');

        $this->client->request('GET', '/tickets?etat=new%00');
        $this->assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/tickets?etat=%ff%fe');
        $this->assertResponseStatusCodeSame(404);
    }

    public function testPagesHoldTwentyTicketsAndKeepTheFilter(): void
    {
        for ($i = 1; $i <= 25; ++$i) {
            $this->createTicket('bob@example.com', TicketStatus::New, title: \sprintf('Lot %02d', $i));
        }
        $this->logIn('bob@example.com');

        $crawler = $this->client->request('GET', '/tickets?etat=new');
        $this->assertCount(20, $this->titles($crawler));
        $this->assertSame('/tickets?etat=new&page=2', $crawler->selectLink('Page suivante')->attr('href'));
        $this->assertCount(0, $crawler->selectLink('Page précédente'));

        $crawler = $this->client->request('GET', '/tickets?etat=new&page=2');
        $this->assertResponseIsSuccessful();
        $this->assertCount(6, $this->titles($crawler));
        $this->assertSame('/tickets?etat=new&page=1', $crawler->selectLink('Page précédente')->attr('href'));
        $this->assertCount(0, $crawler->selectLink('Page suivante'));
        $this->assertSelectorTextContains('nav[aria-label="Pagination"]', 'Page 2 sur 2');

        $this->client->request('GET', '/tickets?etat=new&page=3');
        $this->assertResponseStatusCodeSame(404);
    }

    public function testATitleIsEscaped(): void
    {
        $this->createTicket('alice@example.com', title: '<script>alert(1)</script> & "x"');
        $this->logIn('alice@example.com');

        $this->client->request('GET', '/tickets');

        $html = (string) $this->client->getResponse()->getContent();
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;x&quot;', $html);
    }

    public function testTheNumberOfQueriesDoesNotGrowWithTheNumberOfRows(): void
    {
        $this->logIn('emma@example.com');
        $this->client->request('GET', '/tickets');
        $this->assertResponseIsSuccessful();
        // Une première requête pour chauffer les caches : on compte ensuite la seconde.
        $few = $this->queriesFor('/tickets');

        $agents = ['chloe@example.com', 'david@example.com', 'emma@example.com'];
        $requesters = ['alice@example.com', 'bob@example.com', 'chloe@example.com', 'david@example.com'];
        foreach (range(1, 9) as $i) {
            $this->createTicket($requesters[$i % 4], TicketStatus::Open, $agents[$i % 3], 'Ticket de plus '.$i);
        }
        $this->assertGreaterThanOrEqual(20, (int) $this->connection()->fetchOne('SELECT count(*) FROM ticket'));
        $this->client->loginUser($this->member('emma@example.com'));

        $many = $this->queriesFor('/tickets');

        $this->assertSame($few, $many, 'Plus de lignes, pas plus de requêtes.');
        $this->assertLessThanOrEqual(6, $many, 'La liste doit tenir en quelques requêtes (session, comptage, lignes).');
    }

    public function testTheRootRedirectsToTheList(): void
    {
        $this->logIn('alice@example.com');

        $this->client->request('GET', '/');

        $this->assertResponseRedirects('/tickets');
    }

    public function testAVisitorIsSentToTheLoginForm(): void
    {
        $this->client->request('GET', '/tickets');
        $this->assertResponseRedirects('/connexion');

        $this->client->request('GET', '/tickets/nouveau');
        $this->assertResponseRedirects('/connexion');
    }

    private function queriesFor(string $path): int
    {
        QueryCounter::$count = 0;
        $this->client->request('GET', $path);
        $this->assertResponseIsSuccessful();

        return QueryCounter::$count;
    }

    /**
     * @return list<string>
     */
    private function titles(Crawler $crawler): array
    {
        return $crawler->filter('li.ticket h2 a')->each(static fn (Crawler $a) => trim($a->text()));
    }
}
