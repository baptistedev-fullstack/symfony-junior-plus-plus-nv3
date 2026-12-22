<?php

namespace App\Tests\Ticket;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Deux vrais processus PHP prennent le même ticket au même instant.
 *
 * Les données sont écrites par une connexion à part et validées pour de bon : un processus ne voit pas la transaction
 * de DAMA, qui enveloppe les autres tests. Le test les supprime à la fin, même après un échec.
 */
class TicketDeskConcurrencyTest extends TestCase
{
    private const string PREFIX = 'concurrence-';
    private const int PAUSE_MS = 700;

    private Connection $db;
    private string $tag;

    protected function setUp(): void
    {
        $url = $_SERVER['DATABASE_URL'] ?? getenv('DATABASE_URL');
        $this->assertIsString($url, 'DATABASE_URL est fournie par « symfony php ».');
        $params = (new DsnParser(['postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql']))->parse($url);
        $params['dbname'] = ($params['dbname'] ?? '').'_test';
        $this->db = DriverManager::getConnection($params);
        $this->tag = self::PREFIX.bin2hex(random_bytes(4));
        // Les restes d'un lancement interrompu (Ctrl+C, panne) ne doivent pas s'accumuler.
        $this->cleanUp(self::PREFIX);
    }

    protected function tearDown(): void
    {
        $this->cleanUp(self::PREFIX);
        $this->db->close();
    }

    public function testTwoAgentsTakeTheSameTicket(): void
    {
        $this->member('un');
        $this->member('deux');
        $requester = $this->member('demandeur');
        $this->db->executeStatement(
            "INSERT INTO ticket (status, created_at, title, description, requester_id) VALUES ('new', now() at time zone 'utc', ?, 'Course entre deux agents.', ?)",
            [$this->tag, $requester],
        );
        $ticketId = (int) $this->db->fetchOne('SELECT id FROM ticket WHERE title = ?', [$this->tag]);
        $queuedBefore = (int) $this->db->fetchOne("SELECT count(*) FROM messenger_messages WHERE queue_name = 'default'");

        $startAt = microtime(true) + 3.0;
        $processes = [];
        foreach (['un', 'deux'] as $name) {
            $processes[$name] = new Process(
                [\PHP_BINARY, 'tests/Ticket/apply-in-process.php', (string) $ticketId, $this->email($name), (string) $startAt, (string) self::PAUSE_MS],
                \dirname(__DIR__, 2),
                ['APP_ENV' => 'test'],
                timeout: 60,
            );
            $processes[$name]->start();
        }
        $results = [];
        foreach ($processes as $name => $process) {
            $process->wait();
            $this->assertSame(0, $process->getExitCode(), $name.' : '.$process->getErrorOutput().$process->getOutput());
            $results[$name] = json_decode(trim($process->getOutput()), true, flags: \JSON_THROW_ON_ERROR);
        }

        $outcomes = array_column($results, 'result');
        sort($outcomes);
        $this->assertSame(['ok', 'refused'], $outcomes, 'Un seul agent prend le ticket : '.json_encode($results, \JSON_UNESCAPED_UNICODE));
        $refused = array_find($results, static fn (array $r) => 'refused' === $r['result']);
        $this->assertSame('Ce ticket est « En cours » : cette action n\'est plus possible.', $refused['message'] ?? null);

        $winner = array_key_first(array_filter($results, static fn (array $r) => 'ok' === $r['result']));
        $this->assertIsString($winner);
        $this->assertSame('open', $this->db->fetchOne('SELECT status FROM ticket WHERE id = ?', [$ticketId]));
        $this->assertSame($this->email($winner), $this->db->fetchOne('SELECT m.email FROM ticket t JOIN member m ON m.id = t.agent_id WHERE t.id = ?', [$ticketId]));
        $this->assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM ticket_event WHERE ticket_id = ?', [$ticketId]), 'Une seule ligne d\'historique.');
        $this->assertSame($queuedBefore + 1, (int) $this->db->fetchOne("SELECT count(*) FROM messenger_messages WHERE queue_name = 'default'"), 'Un seul message.');
    }

    private function email(string $name): string
    {
        return $this->tag.'-'.$name.'@example.test';
    }

    private function member(string $name): int
    {
        $this->db->executeStatement(
            "INSERT INTO member (email, display_name, roles, password) VALUES (?, ?, ?, 'sans-importance')",
            [$this->email($name), 'Concurrence '.$name, json_encode('demandeur' === $name ? [] : ['ROLE_AGENT'], \JSON_THROW_ON_ERROR)],
        );

        return (int) $this->db->fetchOne('SELECT id FROM member WHERE email = ?', [$this->email($name)]);
    }

    /**
     * Supprime ce que ce test crée : les messages de la file, l'historique, les tickets, puis les membres.
     */
    private function cleanUp(string $prefix): void
    {
        $this->db->executeStatement(
            'DELETE FROM messenger_messages m USING ticket_event e JOIN ticket t ON t.id = e.ticket_id WHERE t.title LIKE ? AND strpos(m.body, e.id::text) > 0',
            [$prefix.'%'],
        );
        $this->db->executeStatement('DELETE FROM ticket_event WHERE ticket_id IN (SELECT id FROM ticket WHERE title LIKE ?)', [$prefix.'%']);
        $this->db->executeStatement('DELETE FROM ticket WHERE title LIKE ?', [$prefix.'%']);
        $this->db->executeStatement('DELETE FROM member WHERE email LIKE ?', [$prefix.'%']);
    }
}
