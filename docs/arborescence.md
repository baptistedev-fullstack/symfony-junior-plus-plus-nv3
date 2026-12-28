# Arborescence

Chaque fichier suivi par Git a un rôle. La colonne « Origine » dit d'où il vient : `make:user`, `make:voter` et `make:migration` sont les trois makers que ce niveau a lancés (voir [versions.md](versions.md)) ; « recette » désigne un fichier créé par la recette Flex d'un paquet, puis adapté ; « écrit » désigne un fichier écrit pour ce niveau.

Les dossiers `vendor/`, `var/` et les fichiers `.env.local*` ne sont pas suivis par Git (voir [.gitignore](../.gitignore)).

## La racine

| Fichier | Origine | Rôle |
|---|---|---|
| [README.md](../README.md) | écrit | Démarrer, comptes de démonstration, routes, limites |
| [AGENTS.md](../AGENTS.md) | recette | Consignes de la recette Symfony pour les assistants de code |
| [composer.json](../composer.json), [composer.lock](../composer.lock) | recette, puis `composer require` | Les paquets et leurs versions exactes |
| [symfony.lock](../symfony.lock) | recette | Les recettes Flex déjà appliquées |
| [compose.yaml](../compose.yaml), [compose.override.yaml](../compose.override.yaml) | recette, puis écrit | Les services Docker : [docker.md](docker.md) |
| [Dockerfile](../Dockerfile) | écrit | L'image de développement de l'application et du worker |
| [.dockerignore](../.dockerignore) | écrit | Ce que Docker ne copie pas dans l'image |
| [.env](../.env), [.env.dev](../.env.dev), [.env.test](../.env.test) | recette | Valeurs par défaut des variables d'environnement, sans secret |
| [.gitignore](../.gitignore), [.editorconfig](../.editorconfig) | recette | Fichiers ignorés ; réglages d'éditeur |
| [.php-cs-fixer.dist.php](../.php-cs-fixer.dist.php), [phpstan.dist.neon](../phpstan.dist.neon) | écrit | Style du code, analyse statique (niveau 8) |
| [phpunit.dist.xml](../phpunit.dist.xml) | recette | La configuration de PHPUnit |
| [.symfony.local.yaml](../.symfony.local.yaml) | recette | Réglages du serveur local de la CLI Symfony |
| [LICENSE](../LICENSE) | écrit | La licence |

## `bin/`, `public/`, `docker/`

| Fichier | Rôle |
|---|---|
| [bin/console](../bin/console), [bin/phpunit](../bin/phpunit) | Les deux commandes d'entrée |
| [public/index.php](../public/index.php) | Le point d'entrée web |
| [public/css/app.css](../public/css/app.css) | La feuille de style, écrite à la main |
| [docker/entrypoint.sh](../docker/entrypoint.sh) | Au démarrage du conteneur : contrôle le secret de production et chauffe le cache |
| [docker/verifier-secrets-prod.php](../docker/verifier-secrets-prod.php) | Refuse de démarrer en production avec le secret de développement |

## `config/`

| Fichier | Rôle |
|---|---|
| [config/services.yaml](../config/services.yaml) | Les services : le dossier `src/` est autowiré et autoconfiguré ; les redéclarations de `when@test` |
| [config/bundles.php](../config/bundles.php) | Les bundles activés |
| [config/routes.yaml](../config/routes.yaml), `config/routes/` | Les routes viennent des attributs `#[Route]` des contrôleurs ; les fichiers de `routes/` ajoutent celles des bundles |
| [config/packages/security.yaml](../config/packages/security.yaml) | Le fournisseur d'utilisateurs, la connexion, la hiérarchie des rôles, le freinage des échecs ([fiche 3](formations/03-gardes-et-voters.md)) |
| [config/packages/messenger.yaml](../config/packages/messenger.yaml) | La file des emails, les nouvelles tentatives, la file des échecs ([fiche 7](formations/07-notifications.md)) |
| [config/packages/rate_limiter.yaml](../config/packages/rate_limiter.yaml) | La limite d'envoi des emails |
| [config/packages/mailer.yaml](../config/packages/mailer.yaml) | L'expéditeur, le transport, pas de second passage par Messenger |
| [config/packages/doctrine.yaml](../config/packages/doctrine.yaml), [doctrine_migrations.yaml](../config/packages/doctrine_migrations.yaml) | La base ; le dossier des migrations ([base-de-donnees.md](base-de-donnees.md)) |
| [config/packages/lock.yaml](../config/packages/lock.yaml), [cache.yaml](../config/packages/cache.yaml), [framework.yaml](../config/packages/framework.yaml), [form.yaml](../config/packages/form.yaml), [csrf_protection.yaml](../config/packages/csrf_protection.yaml), [routing.yaml](../config/packages/routing.yaml), [translation.yaml](../config/packages/translation.yaml), [twig.yaml](../config/packages/twig.yaml), [validator.yaml](../config/packages/validator.yaml) | Réglages par composant (depuis la 8.2, chaque composant a sa clé de premier niveau) |
| [config/reference.php](../config/reference.php), [config/schema.json](../config/schema.json) | La description de toutes les options des bundles installés, et son schéma JSON. Régénérés par Symfony, à lire plutôt qu'à deviner |
| [config/preload.php](../config/preload.php) | Le préchargement de PHP en production |

Il n'y a **pas** de fichier `workflow.yaml` : le workflow est déclaré par des attributs ([fiche 2](formations/02-as-workflow-et-yaml.md)).

## `src/`

| Fichier | Origine | Rôle |
|---|---|---|
| [src/Kernel.php](../src/Kernel.php) | recette | Le noyau |
| [src/Entity/Member.php](../src/Entity/Member.php) | `make:user` | Un membre : email, nom, rôles, mot de passe. `is()` compare deux membres |
| [src/Entity/Ticket.php](../src/Entity/Ticket.php) | écrit | Un ticket : titre, description, état, demandeur, agent |
| [src/Entity/TicketEvent.php](../src/Entity/TicketEvent.php) | écrit | Une ligne d'historique ([fiche 6](formations/06-journal-d-audit.md)) |
| [src/Repository/MemberRepository.php](../src/Repository/MemberRepository.php) | `make:user` | La lecture des membres |
| [src/Repository/TicketRepository.php](../src/Repository/TicketRepository.php) | écrit | Les tickets visibles par un membre, la liste filtrée et paginée |
| [src/Repository/TicketEventRepository.php](../src/Repository/TicketEventRepository.php) | écrit | L'historique d'un ticket, dans l'ordre |
| [src/Ticket/TicketStatus.php](../src/Ticket/TicketStatus.php) | écrit | Les six états ([fiche 1](formations/01-machine-a-etats.md)) |
| [src/Ticket/TicketWorkflow.php](../src/Ticket/TicketWorkflow.php) | écrit | La machine à états, par attributs ([fiche 2](formations/02-as-workflow-et-yaml.md)) |
| [src/Ticket/TicketDesk.php](../src/Ticket/TicketDesk.php) | écrit | Le bureau des tickets : ouvrir, appliquer une transition, dans une transaction verrouillée ([fiche 5](formations/05-transaction-et-verrou.md)) |
| [src/Ticket/TicketGuard.php](../src/Ticket/TicketGuard.php) | écrit | La garde ([fiche 3](formations/03-gardes-et-voters.md)) |
| [src/Ticket/TicketAssignment.php](../src/Ticket/TicketAssignment.php) | écrit | Celui qui prend le ticket en devient l'agent |
| [src/Ticket/TicketHistory.php](../src/Ticket/TicketHistory.php) | écrit | Écrit la ligne d'historique |
| [src/Ticket/TicketNotifier.php](../src/Ticket/TicketNotifier.php) | écrit | Met les emails en file (un message par destinataire) ; dit qui prévenir |
| [src/Ticket/TicketActor.php](../src/Ticket/TicketActor.php) | écrit | Le membre connecté, tel que Doctrine l'enregistre |
| [src/Ticket/TicketText.php](../src/Ticket/TicketText.php) | écrit | Nettoyer et contrôler les textes saisis (espaces, caractères invisibles) |
| [src/Ticket/TransitionRefused.php](../src/Ticket/TransitionRefused.php) | écrit | L'exception d'un refus, au message affichable |
| [src/Security/Voter/TicketVoter.php](../src/Security/Voter/TicketVoter.php) | `make:voter` | Les droits par transition |
| [src/Controller/HomeController.php](../src/Controller/HomeController.php), [SecurityController.php](../src/Controller/SecurityController.php), [TicketController.php](../src/Controller/TicketController.php) | écrit | Les pages |
| [src/Form/TicketType.php](../src/Form/TicketType.php), [TransitionType.php](../src/Form/TransitionType.php) | écrit | Le formulaire d'ouverture ; le commentaire et le jeton CSRF d'une action |
| [src/Message/TicketChanged.php](../src/Message/TicketChanged.php) | écrit | Le message en file, un par destinataire : l'identifiant d'une ligne d'historique et celui du destinataire |
| [src/MessageHandler/SendTicketEmail.php](../src/MessageHandler/SendTicketEmail.php) | écrit | Envoie l'email, dans le worker |
| [src/DataFixtures/AppFixtures.php](../src/DataFixtures/AppFixtures.php) | écrit | Les données de démonstration : [base-de-donnees.md](base-de-donnees.md) |
| [src/Migrations/Version20261222091517.php](../src/Migrations/Version20261222091517.php) | `make:migration` | Crée les tables |

## `templates/`, `translations/`

| Fichier | Rôle |
|---|---|
| [templates/base.html.twig](../templates/base.html.twig) | La page de base : en-tête, navigation, messages |
| [templates/ticket/index.html.twig](../templates/ticket/index.html.twig), [new.html.twig](../templates/ticket/new.html.twig), [show.html.twig](../templates/ticket/show.html.twig), [_macros.html.twig](../templates/ticket/_macros.html.twig) | La liste, le formulaire d'ouverture, la page d'un ticket (actions et historique), les macros partagées |
| [templates/security/login.html.twig](../templates/security/login.html.twig) | La connexion |
| [templates/email/ticket_changed.html.twig](../templates/email/ticket_changed.html.twig), [ticket_changed.txt.twig](../templates/email/ticket_changed.txt.twig) | L'email, en HTML et en texte |
| [templates/bundles/TwigBundle/Exception/](../templates/bundles/TwigBundle/Exception/error.html.twig) | Les pages d'erreur des visiteurs (403, 404, autres) |

## `tests/`

| Fichier | Ce qu'il vérifie |
|---|---|
| [tests/Ticket/TransitionMatrixTest.php](../tests/Ticket/TransitionMatrixTest.php) | 288 cas : 6 états, 8 transitions, 6 profils ([fiche 8](formations/08-tester-un-processus.md)) |
| [tests/Ticket/TicketWorkflowTest.php](../tests/Ticket/TicketWorkflowTest.php), [TicketStatusTest.php](../tests/Ticket/TicketStatusTest.php), [StatusWritersTest.php](../tests/Ticket/StatusWritersTest.php) | La définition, les libellés, l'écriture de l'état |
| [tests/Ticket/TicketDeskTest.php](../tests/Ticket/TicketDeskTest.php), [TicketDeskConcurrencyTest.php](../tests/Ticket/TicketDeskConcurrencyTest.php), [apply-in-process.php](../tests/Ticket/apply-in-process.php) | Le bureau : refus, annulation, course entre deux processus |
| [tests/Ticket/TicketIdentityTest.php](../tests/Ticket/TicketIdentityTest.php), [ListenerOrderTest.php](../tests/Ticket/ListenerOrderTest.php), [TicketNotifierTest.php](../tests/Ticket/TicketNotifierTest.php), [TicketTextTest.php](../tests/Ticket/TicketTextTest.php) | Deux objets pour un même membre, l'ordre des écouteurs, qui est prévenu, les textes |
| [tests/Ticket/DeskTestCase.php](../tests/Ticket/DeskTestCase.php), [FailureSwitch.php](../tests/Ticket/FailureSwitch.php) | L'aide commune ; la panne à la demande |
| [tests/Controller/](../tests/Controller/TicketPageTest.php) | Les pages, la connexion, les actions, les erreurs |
| [tests/Entity/TicketTest.php](../tests/Entity/TicketTest.php), [tests/Repository/TicketRepositoryTest.php](../tests/Repository/TicketRepositoryTest.php), [MemberRepositoryTest.php](../tests/Repository/MemberRepositoryTest.php), [tests/DataFixtures/AppFixturesTest.php](../tests/DataFixtures/AppFixturesTest.php) | Les entités, les requêtes, le changement de hash d'un mot de passe, les données de démonstration |
| [tests/Security/TicketVoterTest.php](../tests/Security/TicketVoterTest.php) | Un compte qui n'est pas un membre est refusé, avec sa raison |
| [tests/MessageHandler/SendTicketEmailTest.php](../tests/MessageHandler/SendTicketEmailTest.php), [tests/Config/MessengerConfigTest.php](../tests/Config/MessengerConfigTest.php) | L'email, la configuration de la file |
| [tests/Docs/](../tests/Docs/DocsConsistencyTest.php) | La cohérence de cette documentation, et le diagramme |
| [tests/Support/](../tests/Support/TicketWebTestCase.php) | Aides : cas de base des pages, compteur de requêtes SQL, pages d'erreur des visiteurs |
| [tests/verifier-tickets.sh](../tests/verifier-tickets.sh), [tests/compose.prod.yaml](../tests/compose.prod.yaml) | Le parcours complet sur l'image, en mode production : [ci-cd.md](ci-cd.md) |
| [tests/verifier-couverture.php](../tests/verifier-couverture.php) | Contrôle le seuil de couverture ([ci-cd.md](ci-cd.md)) |
| [tests/bootstrap.php](../tests/bootstrap.php), [tests/object-manager.php](../tests/object-manager.php) | Le démarrage des tests ; le chargeur de PHPStan |
| [tests/TrustedHostsTest.php](../tests/TrustedHostsTest.php) | Un hôte inconnu est refusé, les deux noms locaux sont acceptés |

## `docs/` et `.github/`

| Fichier | Rôle |
|---|---|
| [docs/formations/](formations/index.md) | Huit fiches : une par idée |
| [docs/diagramme.md](diagramme.md) | Le diagramme du workflow, contrôlé par un test |
| [docs/base-de-donnees.md](base-de-donnees.md), [docker.md](docker.md), [ci-cd.md](ci-cd.md), [versions.md](versions.md) | Les tables, Docker, la chaîne de contrôle, les versions |
| [.github/workflows/ci.yml](../.github/workflows/ci.yml) | La CI GitHub Actions |
