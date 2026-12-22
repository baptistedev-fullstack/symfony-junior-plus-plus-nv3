<?php

namespace App\Entity;

use App\Repository\TicketRepository;
use App\Ticket\TicketStatus;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: TicketRepository::class)]
#[ORM\Index(columns: ['created_at'])]
class Ticket
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20, enumType: TicketStatus::class)]
    private TicketStatus $status = TicketStatus::New;

    /**
     * Associations en LAZY, et le restent : TicketDesk verrouille la ligne avec refresh() et PESSIMISTIC_WRITE,
     * et PostgreSQL refuse FOR UPDATE sur le côté nullable d'une jointure externe.
     */
    #[ORM\ManyToOne(fetch: 'LAZY')]
    #[ORM\JoinColumn(nullable: true)]
    private ?Member $agent = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\Column(length: 120)]
        private string $title,
        #[ORM\Column(type: Types::TEXT)]
        private string $description,
        #[ORM\ManyToOne(fetch: 'LAZY')]
        #[ORM\JoinColumn(nullable: false)]
        private Member $requester,
        \DateTimeImmutable $createdAt,
    ) {
        // Doctrine enregistre l'heure sans fuseau : on convertit une fois pour toutes en UTC.
        $this->createdAt = $createdAt->setTimezone(new \DateTimeZone('UTC'));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function getRequester(): Member
    {
        return $this->requester;
    }

    public function getAgent(): ?Member
    {
        return $this->agent;
    }

    public function assignTo(Member $agent): void
    {
        $this->agent = $agent;
    }

    public function getStatus(): TicketStatus
    {
        return $this->status;
    }

    /**
     * Réservé au composant Workflow, qui y écrit l'état, et aux données de démonstration :
     * un changement d'état passe ailleurs par TicketDesk.
     */
    public function setStatus(TicketStatus $status): void
    {
        $this->status = $status;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
