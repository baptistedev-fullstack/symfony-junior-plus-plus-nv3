<?php

namespace App\Tests\Controller;

use App\Tests\Support\TicketWebTestCase;
use Twig\Environment;

class ErrorPageTest extends TicketWebTestCase
{
    public function testNotFoundPageIsInFrenchAndKeepsTheLayout(): void
    {
        $this->logIn('alice@example.com');

        $crawler = $this->client->request('GET', '/tickets/2147483647');

        $this->assertResponseStatusCodeSame(404);
        $this->assertSelectorTextSame('h1', 'Cette page n\'existe pas.');
        $this->assertSame('/tickets', $crawler->filter('main a')->attr('href'));
        $this->assertSelectorExists('link[href="/css/app.css"]');
        $this->assertSelectorExists('header nav');
    }

    public function testForbiddenPageIsInFrench(): void
    {
        $twig = static::getContainer()->get(Environment::class);

        $html = $twig->render('@Twig/Exception/error403.html.twig', ['status_code' => 403, 'status_text' => 'Forbidden']);

        $this->assertStringContainsString('<h1>Accès refusé.</h1>', $html);
        $this->assertStringContainsString('<html lang="fr">', $html);
        $this->assertStringContainsString('href="/css/app.css"', $html);
    }

    public function testOtherErrorsAreInFrenchAndHideTheDetails(): void
    {
        $this->logIn('alice@example.com');

        $this->client->request('DELETE', '/tickets');

        $this->assertResponseStatusCodeSame(405);
        $this->assertSelectorTextSame('h1', 'Une erreur est survenue.');
        $html = (string) $this->client->getResponse()->getContent();
        foreach (['Exception', 'Method Not Allowed', 'Symfony', 'vendor/', 'Stack'] as $detail) {
            $this->assertStringNotContainsString($detail, $html);
        }
    }

    public function testTheGenericTemplateIsStandaloneAndHidesDetails(): void
    {
        $twig = static::getContainer()->get(Environment::class);

        $html = $twig->render('@Twig/Exception/error.html.twig', ['status_code' => 500, 'status_text' => 'Internal Server Error', 'exception' => new \RuntimeException('secret technique')]);

        $this->assertStringContainsString('Une erreur est survenue.', $html);
        $this->assertStringNotContainsString('secret technique', $html);
        $this->assertStringNotContainsString('Internal Server Error', $html);
        // Autonome : elle doit s'afficher même si la feuille de style ou la base sont en panne.
        $this->assertStringNotContainsString('<link', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('<html lang="fr">', $html);
        $this->assertStringContainsString('<h1>', $html);
    }

    public function testNoPageLoadsAnythingFromAnotherSiteOrRunsAScript(): void
    {
        $this->logIn('emma@example.com');
        $id = $this->ticketIdByTitle('Demande d\'un second écran');

        foreach (['/tickets', '/tickets/nouveau', '/tickets/'.$id, '/connexion'] as $path) {
            $this->client->request('GET', $path);
            $html = (string) $this->client->getResponse()->getContent();
            $this->assertDoesNotMatchRegularExpression('/<script|(?:src|href|action)="https?:|url\(|@import/i', $html, $path);
        }
        $css = (string) file_get_contents(\dirname(__DIR__, 2).'/public/css/app.css');
        $this->assertDoesNotMatchRegularExpression('/https?:|@import|url\(/i', $css);
    }
}
