<?php

// Usage : php tests/Ticket/apply-in-process.php <id du ticket> <email de l'agent> <dossier des signaux>
//
// Lancé par TicketDeskConcurrencyTest : un vrai processus, avec son propre noyau et sa propre connexion.
// Il dialogue avec le test par ses sorties et des fichiers-signaux :
//   1. ticket chargé (encore « new »), il écrit « PID <numéro> » (le processus PostgreSQL de sa connexion), puis « READY », puis attend que le fichier « go » existe ;
//   2. il prend le ticket dans une transaction qu'il garde ouverte, écrit « APPLIED », puis attend le fichier « release » avant de valider ;
//   3. dernière ligne : {"result":"ok"} ou {"result":"refused","message":"..."}.
// Le test ne donne « RELEASE » qu'après avoir vu les deux transactions ouvertes en même temps, ou l'un des processus
// attendre le verrou de l'autre : la course a donc eu lieu, ou le test échoue.
// Ce test ne prouve que le verrou : il ouvre lui-même la transaction autour du bureau, donc il passe même sans la
// transaction de TicketDesk (celle-ci est vérifiée par TicketDeskTest).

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

[, $ticketId, $email, $signals] = ($_SERVER['argv'] ?? []) + array_fill(0, 4, null);
if (!is_numeric($ticketId) || !\is_string($email) || !\is_string($signals)) {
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

function say(string $line): void
{
    fwrite(\STDOUT, $line."\n");
    fflush(\STDOUT);
}

function waitFor(string $signal): void
{
    // Un signal qui ne vient pas ne doit pas bloquer la suite de tests : le test tue de toute façon ce processus.
    for ($i = 0; $i < 3000 && !file_exists($signal); ++$i) {
        usleep(10000);
    }
    if (!file_exists($signal)) {
        fwrite(\STDERR, "Signal $signal jamais reçu.\n");
        exit(3);
    }
}

say('PID '.$entityManager->getConnection()->fetchOne('SELECT pg_backend_pid()'));
say('READY');
waitFor($signals.'/go');

try {
    $entityManager->wrapInTransaction(function () use ($container, $ticket, $signals): void {
        $container->get(TicketDesk::class)->apply($ticket, TicketWorkflow::TAKE);
        // La transaction reste ouverte : rien n'est visible des autres avant « RELEASE ».
        say('APPLIED');
        waitFor($signals.'/release');
    });
    say(json_encode(['result' => 'ok'], \JSON_THROW_ON_ERROR));
} catch (TransitionRefused $e) {
    say(json_encode(['result' => 'refused', 'message' => $e->getMessage()], \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
}
