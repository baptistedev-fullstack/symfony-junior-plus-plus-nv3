# Versions

Les versions de ce niveau. [tests/Docs/DocsConsistencyTest.php](../tests/Docs/DocsConsistencyTest.php) compare ce document à [composer.lock](../composer.lock), [composer.json](../composer.json), au [Dockerfile](../Dockerfile), à [compose.yaml](../compose.yaml) et à [ci.yml](../.github/workflows/ci.yml) : le test échoue si une version ne correspond plus.

Pour lire une contrainte comme `8.2.*` ou `^3.8`, voir [la fiche sur Composer](https://github.com/baptistedev-fullstack/symfony-debutant-nv1/blob/main/docs/formations/02-composer-et-flex.md).

## Socle

| Élément | Version | Rôle |
|---|---|---|
| PHP | 8.5.14 | Le langage. Version de l'image Docker. `composer.json` exige 8.5.12 au minimum |
| Symfony | 8.2.* | Le framework. Les composants Symfony sont limités à cette branche |
| FrankenPHP | 1.14.3 | Le serveur web et PHP, voir [docker.md](docker.md). L'image de base est épinglée par son digest, l'étiquette est en commentaire dans le [Dockerfile](../Dockerfile) |
| PostgreSQL | 16 | La base, voir [base-de-donnees.md](base-de-donnees.md). Image épinglée par digest |

La CI demande PHP `8.5` : elle reçoit la dernière version disponible de cette branche (voir [ci-cd.md](ci-cd.md)).

**Un paquet du système n'a pas de version figée : `linux-libc-dev`.** Il vient de l'image de base et contient des fichiers du noyau Linux, utiles à la compilation. Des failles y ont été corrigées après la construction de cette image. Le `Dockerfile` installe donc la version la plus récente, celle du jour de la construction. La ligne est à retirer quand une image de base plus récente contient la correction.

**Des failles connues restent dans l'image de PostgreSQL.** Relevé du 2 janvier 2027, avec Trivy : des failles graves y sont signalées, alors que c'est la version la plus récente de cette image. Pour PostgreSQL, presque toutes viennent de `gosu`, un petit outil qui ne sert qu'au démarrage. Il faut attendre que leurs auteurs publient une image corrigée, puis la mettre à jour ici.

## Images épinglées par digest

Une étiquette comme `postgres:16-alpine` peut être repoussée par ses auteurs : le même nom donnerait alors une autre image. Un **digest** (`sha256:…`) désigne une image précise, et ne bouge pas. Trois images sont épinglées ; ce tableau donne le début de chaque digest, et le fichier le reste :

| Image | Début du digest | Étiquette d'origine | Où |
|---|---|---|---|
| FrankenPHP (base de l'application et du worker) | `844173728f93` | `dunglas/frankenphp:1.14.3-php8.5.14-trixie` | [Dockerfile](../Dockerfile) |
| PostgreSQL | `e7642ac3e515` | `postgres:16-alpine` | [compose.yaml](../compose.yaml) et [ci.yml](../.github/workflows/ci.yml) (le service de la CI est le même) |
| Mailpit | `6193f8a6c9c0` | `axllent/mailpit:v1.35.2` | [compose.yaml](../compose.yaml) |

Le digest est celui de l'**index multi-architecture** : Docker en tire l'image qui convient à la machine (Apple Silicon ou Intel).

Les actions de la CI sont épinglées de la même façon, par le SHA du commit de l'action, avec la version en commentaire : `actions/checkout` v7.0.1, `shivammathur/setup-php` 2.40.0, `actions/cache` v6.1.0.

## Ce que ce niveau utilise de nouveau

Chaque ligne a été contrôlée dans le CHANGELOG du composant (dans `vendor/`) ou dans son code, pas dans une description.

| Nouveauté | Depuis | Où |
|---|---|---|
| `#[AsWorkflow]`, `#[Place]`, `#[Transition]` et `WorkflowTrait` : le workflow se déclare dans une classe PHP, sans YAML | Workflow 8.2 | [TicketWorkflow.php](../src/Ticket/TicketWorkflow.php), [TicketStatus.php](../src/Ticket/TicketStatus.php), [la fiche 2](formations/02-as-workflow-et-yaml.md) |
| `before` et `after` sur les attributs `#[As*Listener]` : l'ordre des écouteurs se déclare au lieu de se déduire de priorités | Workflow 8.2 (aussi EventDispatcher 8.2, pour `#[AsEventListener]`) | [TicketNotifier.php](../src/Ticket/TicketNotifier.php), [la fiche 4](formations/04-evenements-et-ecouteurs.md) |
| `!` devant un événement dans `eventsToDispatch` : tous les événements, sauf celui-là | Workflow 8.2 | [TicketWorkflow.php](../src/Ticket/TicketWorkflow.php), [la fiche 4](formations/04-evenements-et-ecouteurs.md#désactiver-announce) |
| `WorkflowType` : `StateMachine` est le type par défaut de `#[AsWorkflow]` | Workflow 8.2 | [la fiche 1](formations/01-machine-a-etats.md) |
| Chaque composant se configure à sa propre racine : `messenger:`, `mailer:`, `lock:`, `rate_limiter:` (et `workflow:` dans l'équivalent YAML de la fiche 2) | 8.2 (un bundle par composant : `MessengerBundle`, `MailerBundle`, `LockBundle`, `RateLimiterBundle`, `WorkflowBundle`) | [messenger.yaml](../config/packages/messenger.yaml), [mailer.yaml](../config/packages/mailer.yaml), [lock.yaml](../config/packages/lock.yaml), [rate_limiter.yaml](../config/packages/rate_limiter.yaml) |
| `CompiledEventDispatcher` : les écouteurs sont décrits à la compilation du conteneur ; appeler `addListener()` dessus est déprécié | EventDispatcher 8.2 | [la fiche 4](formations/04-evenements-et-ecouteurs.md#le-répartiteur-compilé) |
| `ScopedEventDispatcher` : des écouteurs qui vivent le temps d'une commande, sans modifier le répartiteur partagé. `messenger:consume` s'en sert | EventDispatcher 8.2, Messenger 8.2 | [la fiche 4](formations/04-evenements-et-ecouteurs.md#le-répartiteur-compilé) |
| L'option `rate_limiter` d'un transport **du Mailer** : le projet ne l'utilise pas, il limite plutôt la file Messenger, et la fiche 7 dit pourquoi | Mailer 8.2 | [la fiche 7](formations/07-notifications.md#la-limite-des-envois) |

Une chose ancienne, pour ne pas la confondre avec les nouveautés : l'option `rate_limiter` d'un transport **Messenger**, qui limite la file, date d'avant la 8.2.

## Paquets de production (`require`)

| Paquet | Version | Rôle |
|---|---|---|
| `doctrine/doctrine-bundle` | 3.4.2 | Doctrine dans Symfony : la connexion et les services |
| `doctrine/doctrine-migrations-bundle` | 4.0.1 | Les migrations ([base-de-donnees.md](base-de-donnees.md)) |
| `doctrine/orm` | 3.8.0 | Les entités et le verrou de ligne ([fiche 5](formations/05-transaction-et-verrou.md)) |
| `symfony/asset` | v8.2.3 | `asset()` dans Twig, pour la feuille de style |
| `symfony/clock` | v8.2.3 | L'heure injectée, donc simulable en test |
| `symfony/console` | v8.2.3 | `bin/console` |
| `symfony/doctrine-messenger` | v8.2.3 | La file Messenger dans la table `messenger_messages` ([fiche 7](formations/07-notifications.md)) |
| `symfony/dotenv` | v8.2.3 | La lecture de `.env` |
| `symfony/flex` | v2.12.0 | Les recettes à l'installation d'un paquet |
| `symfony/form` | v8.2.3 | Les formulaires d'ouverture et d'action |
| `symfony/framework-bundle` | v8.2.3 | Le noyau du framework |
| `symfony/lock` | v8.2.3 | Le verrou du limiteur d'envoi des emails |
| `symfony/mailer` | v8.2.3 | L'envoi des emails |
| `symfony/messenger` | v8.2.3 | La file, le worker, les nouvelles tentatives |
| `symfony/rate-limiter` | v8.2.3 | La limite d'envoi des emails, et `login_throttling` |
| `symfony/runtime` | v8.2.1 | Le lancement de l'application, dont le mode worker de FrankenPHP |
| `symfony/security-bundle` | v8.2.3 | La connexion, les rôles et le voter ([fiche 3](formations/03-gardes-et-voters.md)) |
| `symfony/translation` | v8.2.3 | Les messages de sécurité en français |
| `symfony/twig-bundle` | v8.2.3 | Les gabarits |
| `symfony/uid` | v8.2.3 | L'identifiant UUID v7 des lignes d'historique ([fiche 6](formations/06-journal-d-audit.md)) |
| `symfony/validator` | v8.2.3 | Les contraintes des formulaires |
| `symfony/workflow` | v8.2.3 | La machine à états ([fiches 1 et 2](formations/01-machine-a-etats.md)) |
| `symfony/yaml` | v8.2.3 | La lecture des fichiers de configuration |
| `twig/extra-bundle` | v3.32.0 | Les extensions de Twig regroupées |
| `twig/intl-extra` | v3.32.0 | Les filtres de format des dates, en français |

`symfony/expression-language` n'est **pas** installé : aucune garde du projet n'est écrite en expression, et la [fiche 3](formations/03-gardes-et-voters.md#la-limite-des-expressions) dit pourquoi.

## Paquets de développement (`require-dev`)

| Paquet | Version | Rôle |
|---|---|---|
| `dama/doctrine-test-bundle` | v8.8.0 | Chaque test s'exécute dans une transaction annulée à la fin |
| `doctrine/doctrine-fixtures-bundle` | 4.3.1 | Les données de démonstration |
| `friendsofphp/php-cs-fixer` | v3.96.2 | Le style du code |
| `phpstan/extension-installer` | 1.4.4 | Branche les extensions de PHPStan toutes seules |
| `phpstan/phpstan` | 2.4.1 | L'analyse statique |
| `phpstan/phpstan-doctrine` | 2.1.10 | PHPStan qui comprend les entités et les requêtes |
| `phpstan/phpstan-symfony` | 2.1.3 | PHPStan qui comprend le conteneur de Symfony |
| `phpunit/phpunit` | 13.5.7 | Les tests |
| `symfony/browser-kit` | v8.2.3 | Le client de test (`createClient()`) |
| `symfony/css-selector` | v8.2.3 | Les sélecteurs CSS du crawler dans les tests de pages |
| `symfony/maker-bundle` | 1.68.0 | `make:user`, `make:entity`, `make:voter`, `make:controller`, `make:migration` |
| `symfony/phpunit-bridge` | v8.2.1 | L'extension PHPUnit de Symfony (horloge simulée) |
| `symfony/process` | v8.2.3 | Le test de concurrence lance de vrais processus PHP |

## Comment le projet a été créé

```bash
symfony new Junior++Nv3 --version=8.2
cd Junior++Nv3
composer config extra.symfony.docker true
composer config allow-plugins.phpstan/extension-installer true
composer require symfony/orm-pack symfony/security-bundle symfony/workflow symfony/form symfony/validator symfony/messenger symfony/doctrine-messenger symfony/mailer symfony/clock symfony/uid symfony/twig-bundle symfony/asset twig/extra-bundle twig/intl-extra
composer require --dev symfony/test-pack symfony/phpunit-bridge symfony/maker-bundle orm-fixtures dama/doctrine-test-bundle phpstan/phpstan phpstan/extension-installer phpstan/phpstan-symfony phpstan/phpstan-doctrine friendsofphp/php-cs-fixer
```

Quatre paquets sont venus plus tard, quand un test les a exigés : `symfony/rate-limiter` (`login_throttling` et la limite d'envoi), `symfony/translation` (les messages de sécurité en français), `symfony/lock` (le verrou du limiteur d'envoi) et, en développement, `symfony/process` (le test de concurrence).

`symfony/orm-pack` et `symfony/test-pack` n'apparaissent pas dans `composer.json` : Flex les « défait » à l'installation et ajoute leurs paquets un par un. Le dossier a un `+` dans son nom, que Composer et Docker Compose refusent : le paquet s'appelle `baptistedev-fullstack/symfony-junior-plus-plus-nv3`, et le projet Compose `junior-plus-plus-nv3`.

Ensuite, chaque fichier que sait produire une commande officielle vient d'elle, puis a été adapté : `Member` (et `MemberRepository`) vient de `make:user`, la migration de `make:migration`, le voter de `make:voter`. Le premier commit de `main` est le squelette que `symfony new` a produit, sans autre changement.

## Durée de vie

`php bin/console about` indique la fin de maintenance de Symfony 8.2 en juillet 2027 : ce n'est pas une version à support long. PHP 8.5 et PostgreSQL 16 sont des versions courantes, et les digests ci-dessus se renouvellent à la main quand il faut mettre à jour.
