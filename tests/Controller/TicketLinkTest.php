<?php

namespace App\Tests\Controller;

use App\DataFixtures\AppFixtures;
use App\Entity\Member;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * La route des liens d'email : une adresse absolue, bâtie sur DEFAULT_URI, qui mène à la vraie page du ticket.
 */
class TicketLinkTest extends WebTestCase
{
    public function testTheLinkOfAnEmailIsAbsoluteAndBuiltFromDefaultUri(): void
    {
        self::bootKernel();

        $url = static::getContainer()->get(UrlGeneratorInterface::class)->generate('app_ticket_show', ['id' => 12], UrlGeneratorInterface::ABSOLUTE_URL);

        $this->assertSame('https://tickets.example.test/tickets/12', $url);
    }

    public function testTheLinkOpensTheTicketForItsRequesterAndHidesItFromOthers(): void
    {
        $client = static::createClient();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        static::getContainer()->get(AppFixtures::class)->load($entityManager);
        $id = (int) static::getContainer()->get(Connection::class)->fetchOne("SELECT id FROM ticket WHERE title = 'Impossible de me connecter au VPN'");
        $path = static::getContainer()->get(UrlGeneratorInterface::class)->generate('app_ticket_show', ['id' => $id]);

        $client->loginUser($this->member($entityManager, 'alice@example.com'));
        $client->request('GET', $path);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame('h1', 'Impossible de me connecter au VPN');

        $client->loginUser($this->member($entityManager, 'bob@example.com'));
        $client->request('GET', $path);
        $this->assertResponseStatusCodeSame(404);

        foreach (['/tickets/0', '/tickets/99999999999999999999'] as $other) {
            $client->request('GET', $other);
            $this->assertResponseStatusCodeSame(404, $other);
        }
    }

    public function testAVisitorIsSentToTheLoginForm(): void
    {
        $client = static::createClient();

        $client->request('GET', '/tickets/1');

        $this->assertResponseRedirects('/connexion');
    }

    private function member(EntityManagerInterface $entityManager, string $email): Member
    {
        $member = $entityManager->getRepository(Member::class)->findOneBy(['email' => $email]);
        $this->assertInstanceOf(Member::class, $member);

        return $member;
    }
}
