<?php

namespace App\MessageHandler;

use App\Entity\Member;
use App\Entity\TicketEvent;
use App\Message\TicketChanged;
use App\Ticket\TicketNotifier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Envoie l'email d'un changement d'état à un destinataire. Il tourne dans le worker, après la validation de la transaction :
 * la ligne d'historique existe, ou n'a jamais existé.
 * Une erreur d'envoi remonte telle quelle : Messenger refait une tentative, puis garde le message dans « failed ».
 */
#[AsMessageHandler]
final readonly class SendTicketEmail
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MailerInterface $mailer,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function __invoke(TicketChanged $message): void
    {
        $line = $this->entityManager->find(TicketEvent::class, $message->eventId);
        // Sans ligne à raconter ou sans destinataire, réessayer ne servirait à rien : le message est acquitté sans erreur.
        if (null === $line) {
            return;
        }
        $recipient = $this->entityManager->find(Member::class, $message->recipientId);
        if (null === $recipient) {
            return;
        }
        // Le message nomme un destinataire, la règle reste celle de TicketNotifier : une personne qui n'en fait pas partie ne reçoit rien.
        if (!array_any(TicketNotifier::recipientsOf($line), static fn (Member $member) => $member->is($recipient))) {
            return;
        }

        $ticket = $line->getTicket();
        // Le titre est saisi par l'utilisateur : sur une seule ligne, il ne peut pas ajouter d'en-tête à l'email.
        $title = trim((string) preg_replace('/\s+/u', ' ', $ticket->getTitle()));

        $this->mailer->send((new TemplatedEmail())
            ->to(new Address($recipient->getEmail(), $recipient->getDisplayName()))
            ->subject(\sprintf('Ticket n° %d : %s', $ticket->getId(), $title))
            ->htmlTemplate('email/ticket_changed.html.twig')
            ->textTemplate('email/ticket_changed.txt.twig')
            ->context([
                'recipient' => $recipient,
                'actor' => $line->getActor(),
                'ticket_id' => $ticket->getId(),
                'title' => $title,
                'action' => $line->getTransitionLabel(),
                'from_status' => $line->getFromStatus()->label(),
                'to_status' => $line->getToStatus()->label(),
                'comment' => $line->getComment(),
                'occurred_at' => $line->getOccurredAt(),
                // Hors requête HTTP : l'adresse du site vient de DEFAULT_URI (router.default_uri).
                'url' => $this->urlGenerator->generate('app_ticket_show', ['id' => $ticket->getId()], UrlGeneratorInterface::ABSOLUTE_URL),
            ]));
    }
}
