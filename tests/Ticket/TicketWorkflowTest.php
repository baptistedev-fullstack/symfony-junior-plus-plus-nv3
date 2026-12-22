<?php

namespace App\Tests\Ticket;

use App\Ticket\TicketStatus;
use App\Ticket\TicketWorkflow;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Workflow\Definition;
use Symfony\Component\Workflow\Transition;

class TicketWorkflowTest extends KernelTestCase
{
    /** Le tableau des transitions, transcrit tel quel : nom => [de, vers]. */
    private const array TABLE = [
        'take' => ['new', 'open'],
        'ask' => ['open', 'waiting'],
        'answer' => ['waiting', 'open'],
        'resume' => ['waiting', 'open'],
        'resolve' => ['open', 'resolved'],
        'reopen' => ['resolved', 'open'],
        'close' => ['resolved', 'closed'],
        'cancel' => ['new', 'cancelled'],
    ];

    private function definition(): Definition
    {
        self::bootKernel();

        return static::getContainer()->get(TicketWorkflow::class)->getDefinition();
    }

    public function testDefinitionMatchesTheTable(): void
    {
        $definition = $this->definition();

        $this->assertEqualsCanonicalizing(['new', 'open', 'waiting', 'resolved', 'closed', 'cancelled'], array_keys($definition->getPlaces()));
        $this->assertSame(['new'], $definition->getInitialPlaces());

        $actual = [];
        foreach ($definition->getTransitions() as $transition) {
            $this->assertInstanceOf(Transition::class, $transition);
            $this->assertCount(1, $transition->getFroms(), $transition->getName());
            $this->assertCount(1, $transition->getTos(), $transition->getName());
            $actual[$transition->getName()] = [$transition->getFroms()[0], $transition->getTos()[0]];
        }
        $this->assertSame(self::TABLE, $actual);
    }

    public function testConstantsMatchTheTransitionNames(): void
    {
        $this->assertSame(
            ['take', 'ask', 'answer', 'resume', 'resolve', 'reopen', 'close', 'cancel'],
            [TicketWorkflow::TAKE, TicketWorkflow::ASK, TicketWorkflow::ANSWER, TicketWorkflow::RESUME, TicketWorkflow::RESOLVE, TicketWorkflow::REOPEN, TicketWorkflow::CLOSE, TicketWorkflow::CANCEL],
        );
    }

    public function testEveryTransitionHasANameForTheHistory(): void
    {
        $names = array_unique(array_map(static fn (Transition $transition) => $transition->getName(), $this->definition()->getTransitions()));

        $this->assertEqualsCanonicalizing($names, array_keys(TicketWorkflow::LABELS));
        $this->assertCount(\count(TicketWorkflow::LABELS), array_unique(TicketWorkflow::LABELS), 'Deux actions ne portent jamais le même nom.');
    }

    public function testPlacesAreTheStatusCases(): void
    {
        $this->assertEqualsCanonicalizing(
            array_map(static fn (TicketStatus $status) => $status->value, TicketStatus::cases()),
            array_keys($this->definition()->getPlaces()),
        );
    }
}
