<?php

namespace App\Tests\Controller;

use App\DataFixtures\AppFixtures;
use App\Entity\Member;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * La route des liens d'email existe, mais la page est l'affaire de la Task 4 : d'ici là, elle ne révèle rien.
 */
class TicketLinkTest extends WebTestCase
{
    public function testTheLinkOfAnEmailIsAbsoluteAndBuiltFromDefaultUri(): void
    {
        self::bootKernel();

        $url = static::getContainer()->get(UrlGeneratorInterface::class)->generate('app_ticket_show', ['id' => 12], UrlGeneratorInterface::ABSOLUTE_URL);

        $this->assertSame('https://tickets.example.test/tickets/12', $url);
    }

    public function testNoTicketIsShownYet(): void
    {
        $client = static::createClient();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        static::getContainer()->get(AppFixtures::class)->load($entityManager);
        $member = $entityManager->getRepository(Member::class)->findOneBy(['email' => 'emma@example.com']);
        $this->assertInstanceOf(Member::class, $member);
        $client->loginUser($member);

        foreach (['/tickets/1', '/tickets/0', '/tickets/99999999999999999999'] as $path) {
            $client->request('GET', $path);
            $this->assertResponseStatusCodeSame(404, $path);
        }
    }

    public function testAVisitorIsSentToTheLoginForm(): void
    {
        $client = static::createClient();

        $client->request('GET', '/tickets/1');

        $this->assertResponseRedirects('/connexion');
    }
}
