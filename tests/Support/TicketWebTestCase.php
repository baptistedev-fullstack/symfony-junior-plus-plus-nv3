<?php

namespace App\Tests\Support;

use App\DataFixtures\AppFixtures;
use App\Entity\Member;
use App\Entity\Ticket;
use App\Ticket\TicketStatus;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Socle des tests de pages : les données de démonstration, une heure figée, un client déjà prêt.
 *
 * Les écritures faites entre deux requêtes passent par la connexion DBAL : après un refus, l'EntityManager d'une
 * requête est fermé, et le noyau est redémarré à chaque requête du client.
 */
abstract class TicketWebTestCase extends WebTestCase
{
    use ClockSensitiveTrait;

    protected KernelBrowser $client;
    protected EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::mockTime('2027-01-04 10:00:00 UTC');
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        static::getContainer()->get(AppFixtures::class)->load($this->entityManager);
        $this->entityManager->clear();
    }

    protected function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    protected function member(string $email): Member
    {
        $member = static::getContainer()->get(EntityManagerInterface::class)->getRepository(Member::class)->findOneBy(['email' => $email]);
        $this->assertInstanceOf(Member::class, $member);

        return $member;
    }

    protected function logIn(string $email): void
    {
        $this->client->loginUser($this->member($email));
    }

    protected function ticketIdByTitle(string $title): int
    {
        $id = $this->connection()->fetchOne('SELECT id FROM ticket WHERE title = ?', [$title]);
        $this->assertNotFalse($id, 'Ticket introuvable : '.$title);

        return (int) $id;
    }

    /**
     * Un ticket de plus, dans l'état voulu, sans historique.
     */
    protected function createTicket(string $requester, TicketStatus $status = TicketStatus::New, ?string $agent = null, string $title = 'Écran noir au démarrage', string $description = 'Le poste ne démarre plus depuis hier.'): int
    {
        $ticket = new Ticket($title, $description, $this->member($requester), new \DateTimeImmutable('2027-01-03 09:00:00 UTC'));
        if (null !== $agent) {
            $ticket->assignTo($this->member($agent));
        }
        $ticket->setStatus($status);
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($ticket);
        $entityManager->flush();
        $entityManager->clear();

        return (int) $ticket->getId();
    }

    protected function statusOf(int $ticketId): string
    {
        return (string) $this->connection()->fetchOne('SELECT status FROM ticket WHERE id = ?', [$ticketId]);
    }

    protected function eventCount(int $ticketId): int
    {
        return (int) $this->connection()->fetchOne('SELECT count(*) FROM ticket_event WHERE ticket_id = ?', [$ticketId]);
    }

    protected function queuedCount(): int
    {
        return (int) $this->connection()->fetchOne("SELECT count(*) FROM messenger_messages WHERE queue_name = 'default'");
    }

    /**
     * Les textes des boutons d'action de la page d'un ticket, dans l'ordre.
     *
     * @return list<string>
     */
    protected function actionButtons(Crawler $crawler): array
    {
        return $crawler->filter('form.transition button')->each(static fn (Crawler $button) => trim($button->text()));
    }

    /**
     * Le jeton CSRF des actions, lu sur la page d'un ticket où le membre connecté a au moins une action.
     */
    protected function transitionToken(int $ticketId): string
    {
        $crawler = $this->client->request('GET', '/tickets/'.$ticketId);
        $this->assertResponseIsSuccessful();
        $token = $crawler->filter('form.transition input[name="transition[_token]"]')->attr('value');
        $this->assertNotEmpty($token);

        return $token;
    }
}
