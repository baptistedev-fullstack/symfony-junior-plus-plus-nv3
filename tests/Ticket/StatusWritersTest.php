<?php

namespace App\Tests\Ticket;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * L'état d'un ticket ne s'écrit que par le workflow. setStatus() reste public (le composant en a besoin) :
 * ce test interdit donc de l'appeler dans le code de l'application, hors données de démonstration.
 */
class StatusWritersTest extends TestCase
{
    public function testOnlyTheWorkflowWritesTheStatus(): void
    {
        $src = \dirname(__DIR__, 2).'/src';
        $offenders = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ('php' !== $file->getExtension() || str_contains($file->getPathname(), '/src/DataFixtures/')) {
                continue;
            }
            foreach (self::statusWritesIn((string) file_get_contents($file->getPathname())) as $line) {
                $offenders[] = substr($file->getPathname(), \strlen($src) + 1).':'.$line;
            }
        }

        $this->assertSame([], $offenders, 'Seul le workflow écrit l\'état d\'un ticket.');
    }

    #[DataProvider('writes')]
    public function testTheScannerSeesEveryFormOfCall(string $code): void
    {
        $this->assertCount(1, self::statusWritesIn('<?php '.$code), $code);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function writes(): iterable
    {
        yield 'appel simple' => ['$ticket->setStatus(TicketStatus::Open);'];
        yield 'nullsafe' => ['$ticket?->setStatus(TicketStatus::Open);'];
        yield 'espace avant la parenthèse' => ['$ticket->setStatus (TicketStatus::Open);'];
        yield 'retour à la ligne' => ["\$ticket\n    ->setStatus\n    (TicketStatus::Open);"];
        yield 'commentaire entre le nom et la parenthèse' => ['$ticket->setStatus/* x */(TicketStatus::Open);'];
        yield 'appel statique' => ['Ticket::setStatus($ticket);'];
        yield 'appel de première classe' => ['$f = $ticket->setStatus(...);'];
        yield 'nom en chaîne' => ['call_user_func([$ticket, \'setStatus\'], TicketStatus::Open);'];
    }

    #[DataProvider('innocent')]
    public function testTheScannerIgnoresWhatIsNotACall(string $code): void
    {
        $this->assertSame([], self::statusWritesIn('<?php '.$code), $code);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function innocent(): iterable
    {
        yield 'commentaire de ligne' => ['// $ticket->setStatus(TicketStatus::Open);'];
        yield 'commentaire dièse' => ['# $ticket?->setStatus(TicketStatus::Open);'];
        yield 'bloc de commentaire' => ['/* $ticket->setStatus(TicketStatus::Open); */'];
        yield 'docblock' => ["/**\n * Appelle ->setStatus(\$status).\n */"];
        yield 'texte' => ['$text = "->setStatus(x)";'];
        yield 'déclaration' => ['public function setStatus(TicketStatus $status): void {}'];
        yield 'autre méthode' => ['$ticket->getStatus();'];
    }

    /**
     * Lecture par jetons PHP : les commentaires et le texte ne comptent pas, les espaces et les retours à la ligne non plus.
     *
     * @return list<int> les lignes où setStatus est appelé ou nommé en chaîne
     */
    private static function statusWritesIn(string $code): array
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($code),
            static fn (\PhpToken $token) => !$token->is([\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT]),
        ));

        $lines = [];
        foreach ($tokens as $i => $token) {
            if ($token->is(\T_CONSTANT_ENCAPSED_STRING) && \in_array($token->text, ["'setStatus'", '"setStatus"'], true)) {
                $lines[] = $token->line;
                continue;
            }
            if (!$token->is(\T_STRING) || 'setStatus' !== $token->text) {
                continue;
            }
            $previous = $tokens[$i - 1] ?? null;
            $next = $tokens[$i + 1] ?? null;
            if ($previous?->is([\T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR, \T_DOUBLE_COLON]) && '(' === $next?->text) {
                $lines[] = $token->line;
            }
        }

        return $lines;
    }
}
