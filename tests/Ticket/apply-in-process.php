<?php

// Usage : php tests/Ticket/apply-in-process.php <id du ticket> <email de l'agent> <instant de départ, en secondes> <pause, en millisecondes>
//
// Lancé par TicketDeskConcurrencyTest : un vrai processus, avec son propre noyau et sa propre connexion.
// Il attend l'instant de départ commun, prend le ticket, puis garde sa transaction ouverte pendant la pause
// avant de la valider : c'est ce qui rend la course certaine à chaque lancement, au lieu d'une chance sur dix.
// Il écrit une ligne de JSON : {"result":"ok"} ou {"result":"refused","message":"..."}.

use App\Entity\Member;
use App\Entity\Ticket;
use App\Kernel;
use App\Ticket\TicketDesk;
use App\Ticket\TicketWorkflow;
use App\Ticket\TransitionRefused;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

require \dirname(__DIR__).'/bootstrap.php';

[, $ticketId, $email, $startAt, $pauseMs] = ($_SERVER['argv'] ?? []) + array_fill(0, 5, null);
if (!is_numeric($ticketId) || !\is_string($email) || !is_numeric($startAt) || !is_numeric($pauseMs)) {
    fwrite(\STDERR, "Arguments invalides.\n");
    exit(2);
}

$kernel = new Kernel('test', (bool) $_SERVER['APP_DEBUG']);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');

$entityManager = $container->get(EntityManagerInterface::class);
$member = $entityManager->getRepository(Member::class)->findOneBy(['email' => $email]);
$ticket = $entityManager->find(Ticket::class, (int) $ticketId);
if (!$member instanceof Member || !$ticket instanceof Ticket) {
    fwrite(\STDERR, "Membre ou ticket introuvable.\n");
    exit(2);
}
$container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($member, 'main', $member->getRoles()));

// Tout est chargé : on attend le top de départ, pour que les deux processus entrent ensemble dans le bureau.
while (microtime(true) < (float) $startAt) {
    usleep(500);
}

try {
    $entityManager->wrapInTransaction(function () use ($container, $ticket, $pauseMs): void {
        $container->get(TicketDesk::class)->apply($ticket, TicketWorkflow::TAKE);
        // La transaction reste ouverte : rien n'est visible des autres avant la fin de la pause.
        usleep((int) $pauseMs * 1000);
    });
    echo json_encode(['result' => 'ok']), "\n";
} catch (TransitionRefused $e) {
    echo json_encode(['result' => 'refused', 'message' => $e->getMessage()], \JSON_UNESCAPED_UNICODE), "\n";
}
