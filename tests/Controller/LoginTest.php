<?php

namespace App\Tests\Controller;

use App\DataFixtures\AppFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class LoginTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        static::getContainer()->get(AppFixtures::class)->load(static::getContainer()->get(EntityManagerInterface::class));
        // Les tentatives ratées sont gardées dans un cache sur disque, que le retour en arrière de la base n'efface pas.
        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    public function testLoginAndLogout(): void
    {
        $this->logIn('alice@example.com', 'motdepasse');

        $this->assertResponseRedirects('/tickets');
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('header', 'Alice Martin');

        $this->client->submitForm('Se déconnecter');
        $this->assertResponseRedirects('/connexion');
        $this->client->request('GET', '/');
        $this->assertResponseRedirects('/connexion');
    }

    public function testWrongPasswordGivesAFrenchMessage(): void
    {
        $this->logIn('alice@example.com', 'mauvais');

        $this->assertResponseRedirects('/connexion');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.form-errors[role="alert"]', 'Identifiants invalides.');
        $this->assertInputValueSame('_username', 'alice@example.com');
        $this->assertInputValueSame('_password', '');
    }

    public function testUnknownEmailGivesTheSameMessage(): void
    {
        $this->logIn('inconnu@example.com', 'motdepasse');

        $this->client->followRedirect();
        $this->assertSelectorTextContains('.form-errors[role="alert"]', 'Identifiants invalides.');
    }

    public function testSixthAttemptIsBlockedEvenWithTheRightPassword(): void
    {
        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $this->logIn('alice@example.com', 'mauvais');
        }

        $this->logIn('alice@example.com', 'motdepasse');

        $this->assertResponseRedirects('/connexion');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.form-errors[role="alert"]', 'Trop de tentatives de connexion échouées');
    }

    public function testLoginNeedsAToken(): void
    {
        $this->client->request('POST', '/connexion', ['_username' => 'alice@example.com', '_password' => 'motdepasse']);

        $this->assertResponseRedirects('/connexion');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.form-errors[role="alert"]', 'Jeton CSRF invalide.');
    }

    public function testEveryPageNeedsALogin(): void
    {
        $this->client->request('GET', '/');

        $this->assertResponseRedirects('/connexion');
    }

    public function testLogoutNeedsAPost(): void
    {
        $this->client->request('GET', '/deconnexion');

        $this->assertResponseStatusCodeSame(405);
    }

    private function logIn(string $email, string $password): void
    {
        $this->client->request('GET', '/connexion');
        $this->client->submitForm('Se connecter', ['_username' => $email, '_password' => $password]);
    }
}
