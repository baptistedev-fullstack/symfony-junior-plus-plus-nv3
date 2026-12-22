<?php

namespace App\Tests\Controller;

use App\Controller\SecurityController;
use App\DataFixtures\AppFixtures;
use Doctrine\DBAL\Connection;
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

    public function testAnOutdatedPasswordHashIsReplacedAtLogin(): void
    {
        // Un compte ancien : le mot de passe est haché avec un coût de 5, alors que le site en demande 4 en test (security.yaml).
        $connection = static::getContainer()->get(Connection::class);
        $old = password_hash('motdepasse', \PASSWORD_BCRYPT, ['cost' => 5]);
        $connection->executeStatement('UPDATE member SET password = ? WHERE email = ?', [$old, 'alice@example.com']);

        $this->logIn('alice@example.com', 'motdepasse');

        $this->assertResponseRedirects('/tickets');
        $new = (string) $connection->fetchOne('SELECT password FROM member WHERE email = ?', ['alice@example.com']);
        $this->assertNotSame($old, $new, 'Le hash ancien est remplacé.');
        $this->assertStringStartsWith('$2y$04$', $new, 'Le nouveau hash suit le coût demandé par le site.');
        $this->assertTrue(password_verify('motdepasse', $new), 'Le mot de passe reste le même.');
        // Les autres comptes ne bougent pas : seul celui qui vient de se connecter est mis à jour.
        $this->assertNotSame($new, (string) $connection->fetchOne('SELECT password FROM member WHERE email = ?', ['bob@example.com']));
    }

    public function testTheLogoutActionNeverRunsInTheController(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('pare-feu');

        (new SecurityController())->logout();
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
