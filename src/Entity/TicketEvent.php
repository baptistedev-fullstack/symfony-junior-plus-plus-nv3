<?php

namespace App\Entity;

use App\Repository\TicketEventRepository;
use App\Ticket\TicketStatus;
use App\Ticket\TicketWorkflow;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Une ligne de l'historique d'un ticket. Aucun modificateur : l'application n'en corrige ni n'en supprime aucune.
 */
#[ORM\Entity(repositoryClass: TicketEventRepository::class)]
class TicketEvent
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private readonly Uuid $id;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private readonly \DateTimeImmutable $occurredAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private readonly Ticket $ticket,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private readonly Member $actor,
        #[ORM\Column(length: 20)]
        private readonly string $transition,
        #[ORM\Column(length: 20, enumType: TicketStatus::class)]
        private readonly TicketStatus $fromStatus,
        #[ORM\Column(length: 20, enumType: TicketStatus::class)]
        private readonly TicketStatus $toStatus,
        #[ORM\Column(type: Types::TEXT, nullable: true)]
        private readonly ?string $comment,
        \DateTimeImmutable $occurredAt,
    ) {
        // L'identifiant existe avant l'enregistrement : le message d'email le porte sans attendre le flush.
        $this->id = Uuid::v7();
        // Doctrine enregistre l'heure sans fuseau : on convertit une fois pour toutes en UTC.
        $this->occurredAt = $occurredAt->setTimezone(new \DateTimeZone('UTC'));
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getTicket(): Ticket
    {
        return $this->ticket;
    }

    public function getActor(): Member
    {
        return $this->actor;
    }

    public function getTransition(): string
    {
        return $this->transition;
    }

    /**
     * Le nom de l'action, en français : « Réponse du demandeur » et « Reprise sans réponse » ont le même départ et la même arrivée.
     */
    public function getTransitionLabel(): string
    {
        return TicketWorkflow::LABELS[$this->transition];
    }

    public function getFromStatus(): TicketStatus
    {
        return $this->fromStatus;
    }

    public function getToStatus(): TicketStatus
    {
        return $this->toStatus;
    }

    public function getComment(): ?string
    {
        return $this->comment;
    }

    public function getOccurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
