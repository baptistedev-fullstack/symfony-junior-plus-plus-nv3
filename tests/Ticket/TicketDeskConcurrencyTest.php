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

    private Connection $db;
    private string $tag;
    private ?string $signals = null;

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
        if (null !== $this->signals) {
            array_map('unlink', glob($this->signals.'/*') ?: []);
            rmdir($this->signals);
        }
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

        $signals = sys_get_temp_dir().'/'.$this->tag;
        mkdir($signals);
        $this->signals = $signals;
        $processes = [];
        $output = ['un' => '', 'deux' => ''];
        foreach (['un', 'deux'] as $name) {
            $processes[$name] = new Process(
                [\PHP_BINARY, 'tests/Ticket/apply-in-process.php', (string) $ticketId, $this->email($name), $signals],
                \dirname(__DIR__, 2),
                ['APP_ENV' => 'test'],
                timeout: 90,
            );
            $processes[$name]->start();
        }
        $read = static function () use ($processes, &$output): void {
            foreach ($processes as $name => $process) {
                $output[$name] .= $process->getIncrementalOutput();
            }
        };
        $fail = fn (string $why) => $this->fail($why.' Sorties : '.json_encode($output, \JSON_UNESCAPED_UNICODE).' Erreurs : '.implode(' | ', array_map(static fn (Process $p) => $p->getErrorOutput(), $processes)));

        try {
            // Barrière : les deux ont chargé le ticket, encore « new », avant que quiconque le prenne.
            $this->waitUntil(function () use ($read, &$output) {
                $read();

                return 2 === \count(array_filter($output, static fn (string $o) => str_contains($o, "READY\n")));
            }, $fail, 'Les deux processus ne sont pas prêts à temps.');
            touch($signals.'/go');

            // La course doit avoir lieu : les deux transactions ouvertes ensemble (sans verrou), ou l'une qui attend
            // le verrou de l'autre (avec verrou). Sinon, le test échoue au lieu de passer sans rien prouver.
            $this->waitUntil(function () use ($read, &$output) {
                $read();
                $applied = \count(array_filter($output, static fn (string $o) => str_contains($o, "APPLIED\n")));

                return 2 === $applied || ($applied >= 1 && $this->aProcessWaitsForTheOther($output));
            }, $fail, 'Les deux processus ne se sont pas croisés (ni deux transactions ouvertes, ni une attente de verrou).');
        } finally {
            touch($signals.'/release');
        }

        $results = [];
        foreach ($processes as $name => $process) {
            $process->wait();
            $this->assertSame(0, $process->getExitCode(), $name.' : '.$process->getErrorOutput().$process->getOutput());
            $lines = explode("\n", trim($output[$name].$process->getIncrementalOutput()));
            $results[$name] = json_decode((string) end($lines), true, flags: \JSON_THROW_ON_ERROR);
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

    /**
     * @param \Closure():bool        $condition
     * @param \Closure(string):never $fail
     */
    private function waitUntil(\Closure $condition, \Closure $fail, string $why, float $seconds = 30.0): void
    {
        $deadline = microtime(true) + $seconds;
        while (!$condition()) {
            if (microtime(true) > $deadline) {
                $fail($why);
            }
            usleep(20000);
        }
    }

    /**
     * Vu par une troisième connexion : l'un des deux processus du test attend un verrou de ligne tenu par l'autre
     * (SELECT ... FOR UPDATE, ou UPDATE sans verrou). Seuls comptent leurs deux connexions, repérées par leur numéro de
     * processus PostgreSQL (ligne « PID » de leur sortie) : la session d'un autre outil, ou d'un autre test, ne fausse rien.
     *
     * @param array<string, string> $output
     */
    private function aProcessWaitsForTheOther(array $output): bool
    {
        $pids = [];
        foreach ($output as $text) {
            if (1 !== preg_match('/^PID (\d+)$/m', $text, $match)) {
                return false;
            }
            $pids[] = (int) $match[1];
        }

        return (int) $this->db->fetchOne(
            'SELECT count(*) FROM pg_stat_activity WHERE pid = ANY(:pids) AND pg_blocking_pids(pid) && :pids',
            ['pids' => '{'.implode(',', $pids).'}'],
        ) > 0;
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
