<?php

namespace App\Tests\Docs;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Le diagramme de docs/diagramme.md est la sortie de « workflow:dump ticket --dump-format=mermaid », recopiée telle quelle :
 * une transition ajoutée, retirée ou renommée dans TicketWorkflow fait échouer ce test tant que la doc n'est pas refaite.
 */
final class DiagramTest extends KernelTestCase
{
    private const string DOC = __DIR__.'/../../docs/diagramme.md';

    public function testDiagramMatchesTheCode(): void
    {
        $this->assertSame($this->dump(), $this->diagramInTheDoc());
    }

    public function testTheDumpIsTheSameEveryTime(): void
    {
        $this->assertSame($this->dump(), $this->dump());
    }

    private function dump(): string
    {
        $application = new Application(self::bootKernel());
        $tester = new CommandTester($application->find('workflow:dump'));
        $tester->execute(['name' => 'ticket', '--dump-format' => 'mermaid']);

        $tester->assertCommandIsSuccessful();

        return rtrim($tester->getDisplay());
    }

    private function diagramInTheDoc(): string
    {
        $doc = file_get_contents(self::DOC);
        $this->assertIsString($doc, 'docs/diagramme.md est introuvable.');
        $this->assertSame(1, preg_match('/^```mermaid\n(.*?)\n```$/ms', $doc, $block), 'docs/diagramme.md doit contenir un bloc mermaid.');
        \assert(isset($block[1]));

        return rtrim($block[1]);
    }
}
