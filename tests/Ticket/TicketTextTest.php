<?php

namespace App\Tests\Ticket;

use App\Ticket\TicketText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TicketTextTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function trimmed(): iterable
    {
        yield 'espaces ordinaires' => ["  texte \t\n", 'texte'];
        yield 'espace insécable, large et idéographique' => ["\u{00A0}\u{2003}\u{3000}texte\u{3000}\u{00A0}", 'texte'];
        yield 'largeur nulle et ordre des octets' => ["\u{200B}\u{200D}\u{2060}\u{FEFF}texte", 'texte'];
        yield 'lettres vides' => ["\u{3164}\u{2800}texte\u{115F}\u{1160}\u{FFA0}", 'texte'];
        yield 'rien que de l\'invisible' => ["\u{200B} \u{3164}\u{2800}", ''];
        yield 'l\'intérieur ne change pas' => ["a \u{200B} b", 'a '."\u{200B}".' b'];
        yield 'zéro est un texte' => [' 0 ', '0'];
    }

    #[DataProvider('trimmed')]
    public function testTrimRemovesWhatCannotBeSeenAtTheEdges(string $text, string $expected): void
    {
        $this->assertSame($expected, TicketText::trim($text));
    }

    public function testALimitIsWrittenWithASpaceBetweenThousands(): void
    {
        $this->assertSame('2 000', TicketText::limit(2000));
        $this->assertSame('120', TicketText::limit(120));
        $this->assertSame('5 000', TicketText::limit(5000));
    }

    public function testNulAndInvalidUtf8AreNotStorable(): void
    {
        $this->assertTrue(TicketText::isStorable("Café \u{1F600}"));
        $this->assertFalse(TicketText::isStorable("a\0b"));
        $this->assertFalse(TicketText::isStorable("caf\xE9"));
    }
}
