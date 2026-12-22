<?php

namespace App\Tests\Ticket;

use App\Ticket\TicketStatus;
use PHPUnit\Framework\TestCase;

class TicketStatusTest extends TestCase
{
    public function testEveryStatusHasItsFrenchLabel(): void
    {
        $labels = array_map(static fn (TicketStatus $status) => $status->label(), TicketStatus::cases());

        $this->assertSame(['Nouveau', 'En cours', 'En attente', 'Résolu', 'Clos', 'Annulé'], $labels);
    }

    public function testStatusesAreStoredUnderTheirEnglishName(): void
    {
        $values = array_map(static fn (TicketStatus $status) => $status->value, TicketStatus::cases());

        $this->assertSame(['new', 'open', 'waiting', 'resolved', 'closed', 'cancelled'], $values);
    }
}
