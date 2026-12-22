<?php

namespace App\Tests\MessageHandler;

use App\Message\TicketChanged;
use App\MessageHandler\SendTicketEmail;
use App\Tests\Ticket\DeskTestCase;
use App\Ticket\TicketStatus;
use App\Ticket\TicketWorkflow;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\Mime\Email;
use Symfony\Component\Uid\Uuid;

class SendTicketEmailTest extends DeskTestCase
{
    use MailerAssertionsTrait;

    private const string COMMENT = "Voir <script>alert('x')</script> & <b>gras</b>\nDeuxième ligne.";

    public function testEmailContent(): void
    {
        $ticket = $this->ticket('alice@example.com', TicketStatus::Open, 'chloe@example.com', "Écran noir\r\nBcc: pirate@example.com");
        $id = $this->ticketId($ticket);
        $this->logIn('chloe@example.com');
        $this->desk->apply($ticket, TicketWorkflow::RESOLVE, self::COMMENT);

        $this->deliver();

        $this->assertEmailCount(1);
        $email = $this->email();
        $this->assertSame(['alice@example.com'], array_map(static fn ($a) => $a->getAddress(), $email->getTo()));
        $this->assertSame([], $email->getBcc(), 'Le titre ne glisse pas d\'en-tête.');
        $this->assertSame([], $email->getCc());
        $this->assertSame(\sprintf('Ticket n° %d : Écran noir Bcc: pirate@example.com', $id), $email->getSubject());
        $this->assertDoesNotMatchRegularExpression('/\R(?=Bcc:)/i', $email->toString(), 'Aucun en-tête Bcc dans le message.');
        $this->assertDoesNotMatchRegularExpression('/[\r\n]/', (string) $email->getSubject());

        $link = \sprintf('https://tickets.example.test/tickets/%d', $id);
        $html = (string) $email->getHtmlBody();
        $text = (string) $email->getTextBody();
        foreach ([$html, $text] as $body) {
            $this->assertStringContainsString('Résolu', $body, 'L\'état est écrit en français.');
            $this->assertStringContainsString($link, $body);
            $this->assertStringContainsString('Chloé Durand', $body);
            $this->assertStringNotContainsString('resolved', $body);
            $this->assertStringContainsString('Son commentaire', $body);
            // L'horloge est figée à 10:00 UTC : l'email donne l'heure de Paris.
            $this->assertStringContainsString('04/01/2027 à 11:00', $body);
        }
        // HTML : le commentaire est échappé, ses lignes sont gardées.
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(&#039;x&#039;)&lt;/script&gt; &amp; &lt;b&gt;gras&lt;/b&gt;', $html);
        $this->assertStringContainsString('<br />', $html);
        $this->assertStringContainsString('<a href="'.$link.'"', $html);
        // Texte : tel que saisi, sans entités.
        $this->assertStringContainsString(self::COMMENT, $text);
        // Le retour à la ligne du titre ne reste pas dans le HTML ; son échappement est vérifié par testTheTitleIsEscapedInTheHtml.
        $this->assertStringNotContainsString("Écran noir\r\nBcc", $html);
    }

    public function testTheTitleIsEscapedInTheHtml(): void
    {
        $ticket = $this->ticket('alice@example.com', TicketStatus::New, null, '<i>Titre</i> & "co"');
        $this->logIn('chloe@example.com');
        $this->desk->apply($ticket, TicketWorkflow::TAKE);

        $this->deliver();

        $html = (string) $this->email()->getHtmlBody();
        $this->assertStringNotContainsString('<i>Titre</i>', $html);
        $this->assertStringContainsString('&lt;i&gt;Titre&lt;/i&gt; &amp; &quot;co&quot;', $html);
    }

    public function testNoCommentSectionWithoutAComment(): void
    {
        $ticket = $this->ticket('alice@example.com');
        $this->logIn('chloe@example.com');
        $this->desk->apply($ticket, TicketWorkflow::TAKE);

        $this->deliver();

        $this->assertStringNotContainsString('Son commentaire', (string) $this->email()->getTextBody());
        $this->assertStringNotContainsString('Son commentaire', (string) $this->email()->getHtmlBody());
    }

    public function testACommentOfZeroIsStillShown(): void
    {
        $ticket = $this->ticket('alice@example.com', TicketStatus::Open, 'chloe@example.com');
        $this->logIn('chloe@example.com');
        $this->desk->apply($ticket, TicketWorkflow::RESOLVE, '0');

        $this->deliver();

        $this->assertStringContainsString("Son commentaire :\n0", (string) $this->email()->getTextBody());
        $this->assertStringContainsString('<blockquote', (string) $this->email()->getHtmlBody());
    }

    public function testAMissingEventIsAcknowledged(): void
    {
        $handler = static::getContainer()->get(SendTicketEmail::class);

        $handler(new TicketChanged(Uuid::v7(), $this->member('alice@example.com')->getId() ?? 0));

        $this->assertEmailCount(0);
    }

    public function testAMissingRecipientIsAcknowledged(): void
    {
        $ticket = $this->ticket('alice@example.com');
        $this->logIn('chloe@example.com');
        $this->desk->apply($ticket, TicketWorkflow::TAKE);
        $message = $this->queuedMessages()[0];
        $this->assertInstanceOf(TicketChanged::class, $message);

        static::getContainer()->get(SendTicketEmail::class)(new TicketChanged($message->eventId, 2147483647));

        $this->assertEmailCount(0);
    }

    public function testNobodyToNotifyMeansNoEmail(): void
    {
        $ticket = $this->ticket('alice@example.com');
        $this->logIn('alice@example.com');
        $this->desk->apply($ticket, TicketWorkflow::CANCEL);
        $eventId = Uuid::fromString((string) $this->connection()->fetchOne('SELECT id FROM ticket_event WHERE ticket_id = ?', [$this->ticketId($ticket)]));

        static::getContainer()->get(SendTicketEmail::class)(new TicketChanged($eventId, $this->member('alice@example.com')->getId() ?? 0));

        $this->assertEmailCount(0);
    }

    /**
     * Le message nomme un destinataire, mais le handler relit la règle : une personne qui n'en fait pas partie ne reçoit rien.
     */
    public function testAPersonWhoIsNotARecipientOfTheEventReceivesNothing(): void
    {
        $ticket = $this->ticket('alice@example.com', TicketStatus::Resolved, 'chloe@example.com');
        $this->logIn('emma@example.com');
        $this->desk->apply($ticket, TicketWorkflow::CLOSE);
        $message = $this->queuedMessages()[0];
        $this->assertInstanceOf(TicketChanged::class, $message);
        $handler = static::getContainer()->get(SendTicketEmail::class);

        // Bob n'est ni le demandeur ni l'agent, Emma est l'auteur de la clôture.
        foreach (['bob@example.com', 'emma@example.com'] as $email) {
            $handler(new TicketChanged($message->eventId, $this->member($email)->getId() ?? 0));
        }

        $this->assertEmailCount(0);
    }

    public function testTheRequesterIsToldTheTicketIsClosedWithoutBeingInvitedToAnythingElse(): void
    {
        $ticket = $this->ticket('alice@example.com', TicketStatus::Resolved, 'chloe@example.com');
        $this->logIn('emma@example.com');
        $this->desk->apply($ticket, TicketWorkflow::CLOSE);

        $this->deliver();

        $this->assertEmailCount(2);
        $toRequester = self::getMailerMessages()[0];
        $this->assertInstanceOf(Email::class, $toRequester);
        $this->assertSame(['alice@example.com'], array_map(static fn ($a) => $a->getAddress(), $toRequester->getTo()));
        foreach ([(string) $toRequester->getHtmlBody(), (string) $toRequester->getTextBody()] as $body) {
            $this->assertStringContainsString('Emma Laurent', $body);
            $this->assertStringContainsString('« Clos »', $body);
            foreach (['Rouvrir', 'Répondre', 'Reprendre', 'Résoudre', 'répondre'] as $invitation) {
                $this->assertStringNotContainsString($invitation, $body);
            }
        }
    }

    public function testAnAnswerAndAResumeWithoutAnAnswerAreTold(): void
    {
        // Même départ (« En attente »), même arrivée (« En cours ») : l'email dit laquelle des deux actions a eu lieu.
        $answered = $this->ticket('alice@example.com', TicketStatus::Waiting, 'chloe@example.com');
        $this->logIn('alice@example.com');
        $this->desk->apply($answered, TicketWorkflow::ANSWER, 'Voici la réponse.');
        $resumed = $this->ticket('alice@example.com', TicketStatus::Waiting, 'chloe@example.com');
        $this->logIn('chloe@example.com');
        $this->desk->apply($resumed, TicketWorkflow::RESUME, 'Sans nouvelles, je reprends.');

        $this->deliver();

        $this->assertEmailCount(2);
        [$toAgent, $toRequester] = self::getMailerMessages();
        $this->assertInstanceOf(Email::class, $toAgent);
        $this->assertInstanceOf(Email::class, $toRequester);
        $this->assertSame(['chloe@example.com'], array_map(static fn ($a) => $a->getAddress(), $toAgent->getTo()));
        $this->assertSame(['alice@example.com'], array_map(static fn ($a) => $a->getAddress(), $toRequester->getTo()));
        foreach ([(string) $toAgent->getHtmlBody(), (string) $toAgent->getTextBody()] as $body) {
            $this->assertStringContainsString('Réponse du demandeur', $body);
            $this->assertStringNotContainsString('Reprise sans réponse', $body);
        }
        foreach ([(string) $toRequester->getHtmlBody(), (string) $toRequester->getTextBody()] as $body) {
            $this->assertStringContainsString('Reprise sans réponse', $body);
            $this->assertStringContainsString('Sans nouvelles, je reprends.', $body);
            $this->assertStringNotContainsString('Réponse du demandeur', $body);
            $this->assertStringNotContainsString('Répondre', $body, 'Aucune invitation à une action que le demandeur ne peut pas faire.');
        }
    }

    public function testTheEmailDoesNotGoThroughTheQueueAgain(): void
    {
        $ticket = $this->ticket('alice@example.com');
        $this->logIn('chloe@example.com');
        $this->desk->apply($ticket, TicketWorkflow::TAKE);
        $this->assertSame(1, $this->queuedCount());

        $this->deliver();

        $this->assertQueuedEmailCount(0);
        $this->assertSame(1, $this->queuedCount(), 'Aucun message de plus dans la file.');
        // Aucun vrai email pendant les tests, même avec Mailpit démarré : MAILER_DSN est fixé dans config/packages/mailer.yaml.
        $this->assertSame('null://', $this->getMailerEvent()?->getTransport());
    }

    private function deliver(): void
    {
        $handler = static::getContainer()->get(SendTicketEmail::class);
        foreach ($this->queuedMessages() as $message) {
            $this->assertInstanceOf(TicketChanged::class, $message);
            $handler($message);
        }
    }

    private function email(): Email
    {
        $email = self::getMailerMessage();
        $this->assertInstanceOf(Email::class, $email);

        return $email;
    }
}
