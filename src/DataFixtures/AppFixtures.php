<?php

namespace App\DataFixtures;

use App\Entity\Member;
use App\Entity\Ticket;
use App\Entity\TicketEvent;
use App\Ticket\TicketStatus;
use App\Ticket\TicketWorkflow;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Données de démonstration, sans hasard et à horloge fixe : deux chargements donnent les mêmes tickets.
 * Chaque historique est écrit transition par transition et mène à l'état du ticket.
 */
class AppFixtures extends Fixture
{
    /** Mot de passe commun, réservé au développement : il est publié dans le README. */
    public const string PASSWORD = 'motdepasse';

    /**
     * Les états de départ et d'arrivée de chaque transition. TicketWorkflow en est la seule référence :
     * un test vérifie que ce tableau la suit.
     *
     * @var array<string, array{TicketStatus, TicketStatus}>
     */
    private const array TRANSITIONS = [
        TicketWorkflow::TAKE => [TicketStatus::New, TicketStatus::Open],
        TicketWorkflow::ASK => [TicketStatus::Open, TicketStatus::Waiting],
        TicketWorkflow::ANSWER => [TicketStatus::Waiting, TicketStatus::Open],
        TicketWorkflow::RESUME => [TicketStatus::Waiting, TicketStatus::Open],
        TicketWorkflow::RESOLVE => [TicketStatus::Open, TicketStatus::Resolved],
        TicketWorkflow::REOPEN => [TicketStatus::Resolved, TicketStatus::Open],
        TicketWorkflow::CLOSE => [TicketStatus::Resolved, TicketStatus::Closed],
        TicketWorkflow::CANCEL => [TicketStatus::New, TicketStatus::Cancelled],
    ];

    public function __construct(private readonly UserPasswordHasherInterface $hasher)
    {
    }

    public function load(ObjectManager $manager): void
    {
        $alice = $this->member($manager, 'alice@example.com', 'Alice Martin');
        $bob = $this->member($manager, 'bob@example.com', 'Bob Lefèvre');
        $chloe = $this->member($manager, 'chloe@example.com', 'Chloé Durand', [Member::ROLE_AGENT]);
        $david = $this->member($manager, 'david@example.com', 'David Moreau', [Member::ROLE_AGENT]);
        $emma = $this->member($manager, 'emma@example.com', 'Emma Laurent', [Member::ROLE_MANAGER]);

        $opening = new \DateTimeImmutable('2026-12-14 09:00:00 UTC');
        $day = 0;
        $add = function (string $title, string $description, Member $requester, array $steps = []) use ($manager, $opening, &$day): void {
            $createdAt = $opening->modify(\sprintf('+%d days', $day++));
            $manager->persist($ticket = new Ticket($title, $description, $requester, $createdAt));
            $at = $createdAt;
            foreach ($steps as [$name, $actor, $comment]) {
                $at = $at->modify('+2 hours');
                [$from, $to] = self::TRANSITIONS[$name];
                if (TicketWorkflow::TAKE === $name) {
                    $ticket->assignTo($actor);
                }
                $ticket->setStatus($to);
                $manager->persist(new TicketEvent($ticket, $actor, $name, $from, $to, $comment, $at));
            }
        };

        $add('Impossible de me connecter au VPN', 'Depuis ce matin, le VPN refuse mon mot de passe alors que la messagerie accepte le même.', $alice);
        $add('Demande d\'un second écran', 'Je travaille souvent sur deux documents à la fois : un second écran m\'aiderait beaucoup.', $alice, [
            [TicketWorkflow::TAKE, $chloe, null],
            [TicketWorkflow::ASK, $chloe, 'Quelle taille d\'écran vous faut-il ?'],
            [TicketWorkflow::RESUME, $chloe, 'Pas de réponse depuis trois jours : je reprends avec le modèle standard de 24 pouces.'],
        ]);
        $add('L\'imprimante du 2e étage n\'imprime plus', 'Le travail part, mais rien ne sort. Le voyant orange clignote.', $bob, [
            [TicketWorkflow::TAKE, $chloe, null],
            [TicketWorkflow::ASK, $chloe, 'Quel message affiche l\'écran de l\'imprimante ?'],
        ]);
        $add('Accès au dossier partagé Comptabilité', 'Je dois remplacer Sophie pendant ses congés et n\'ai pas accès au dossier Comptabilité.', $bob, [
            [TicketWorkflow::TAKE, $david, null],
            [TicketWorkflow::RESOLVE, $david, 'Accès ajouté pour trois semaines.'],
        ]);
        $add('Mot de passe de la messagerie oublié', 'Je ne retrouve plus mon mot de passe et le lien de réinitialisation n\'arrive pas.', $alice, [
            [TicketWorkflow::TAKE, $david, null],
            [TicketWorkflow::RESOLVE, $david, 'Mot de passe réinitialisé, à changer à la prochaine connexion.'],
            [TicketWorkflow::CLOSE, $alice, 'Merci, tout fonctionne.'],
        ]);
        $add('Commande d\'un clavier', 'Mon clavier a perdu des touches.', $bob, [
            [TicketWorkflow::CANCEL, $bob, 'Un collègue m\'en a prêté un.'],
        ]);
        $add('Installation de Docker sur mon poste', 'J\'ai besoin de Docker pour le projet de la semaine prochaine.', $alice, [
            [TicketWorkflow::TAKE, $chloe, null],
            [TicketWorkflow::ASK, $chloe, 'Quel est le numéro d\'inventaire du poste ?'],
            [TicketWorkflow::ANSWER, $alice, 'Le poste porte l\'étiquette PC-0427.'],
        ]);
        $add('Écran qui scintille', 'L\'écran scintille par moments, surtout en début de journée.', $bob, [
            [TicketWorkflow::TAKE, $david, null],
            [TicketWorkflow::RESOLVE, $david, 'Câble remplacé.'],
            [TicketWorkflow::REOPEN, $bob, 'Le problème est revenu ce matin.'],
        ]);
        $add('Renouvellement du badge d\'accès', 'Mon badge ne s\'ouvre plus sur le parking.', $chloe, [
            [TicketWorkflow::TAKE, $david, null],
        ]);
        $add('Question sur le forfait mobile', 'Mon forfait comprend-il les appels depuis l\'étranger ?', $bob);
        $add('Wi-Fi instable en salle de réunion', 'La connexion tombe toutes les dix minutes environ.', $alice, [
            [TicketWorkflow::TAKE, $david, null],
            [TicketWorkflow::ASK, $david, 'Cela arrive-t-il dans toutes les salles ou seulement dans la salle Seine ?'],
        ]);

        $manager->flush();
    }

    /**
     * @param list<string> $roles
     */
    private function member(ObjectManager $manager, string $email, string $displayName, array $roles = []): Member
    {
        $member = new Member($email, $displayName, $roles);
        $member->setPassword($this->hasher->hashPassword($member, self::PASSWORD));
        $manager->persist($member);

        return $member;
    }
}
