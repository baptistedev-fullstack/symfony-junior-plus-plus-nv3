# Symfony Junior++ Nv3 : un suivi de tickets bâti autour d'une machine à états

Treizième niveau du parcours de formation Symfony, et troisième du palier Junior++. Le projet est un outil de suivi de demandes d'assistance : un membre ouvre un ticket, un agent le prend, pose une question, le résout, le demandeur le clôt ou le rouvre.

Le but n'est pas le suivi de tickets, mais **ce qu'il faut savoir quand un objet suit un parcours avec des règles** :

- **modéliser** ce parcours comme une machine à états, avec `#[AsWorkflow]` (nouveau en Symfony 8.2) et son équivalent YAML ;
- **décider** qui a le droit de faire chaque transition (un voter), et pourquoi on refuse (une garde, avec une seule raison en français) ;
- **réagir** à chaque changement par des écouteurs, dans le bon ordre (`before` / `after`) ;
- **tout faire ou rien faire** : l'état, l'historique et l'email en file dans une seule transaction, avec un verrou quand deux personnes agissent au même instant ;
- **garder une trace** : une ligne d'historique par changement d'état ;
- **prévenir par email** sans ralentir la requête, avec Messenger, Mailer et une limite d'envoi ;
- **tester un processus** : 252 cas de droits, deux vrais processus en concurrence, et un parcours réel sur l'image Docker.

Ce dépôt se lit : le code d'un côté, la documentation de l'autre. Commencez par [le guide de formation](docs/formations/index.md).

## Prérequis

- Avoir suivi le [niveau précédent](https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv2) (un agrégateur qui appelle d'autres API), ou connaître les routes, les services, Twig, Doctrine, la sécurité et les tests de Symfony : ils ne sont pas réexpliqués ici.
- Docker avec Docker Compose. C'est tout ce qu'il faut pour la première façon de démarrer.
- `curl`, pour parler à l'application ; `jq` et `awk` pour le script de contrôle ([tests/verifier-tickets.sh](tests/verifier-tickets.sh)).
- Pour la seconde façon : PHP 8.5.12 ou plus avec les extensions `intl`, `pdo_pgsql` et `pcntl`, Composer et la [Symfony CLI](https://symfony.com/download). Docker reste utile pour la base et Mailpit.

## Démarrage avec Docker

```bash
git clone https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv3.git
cd symfony-junior-plus-plus-nv3
docker compose up -d --build --wait database app mailer
docker compose exec app php bin/console doctrine:migrations:migrate --no-interaction
docker compose exec app php bin/console doctrine:fixtures:load --no-interaction
docker compose up -d --wait worker
```

**L'ordre compte.** Le worker, qui envoie les emails, lit la table `messenger_messages`, créée par la migration : sans elle, il s'arrête et `up --wait` échoue. D'où : la base, le site et Mailpit ; les migrations ; les données de démonstration ; **puis** le worker. L'explication est dans [docs/docker.md](docs/docker.md#lordre-de-démarrage).

L'application répond sur <http://127.0.0.1:8080>. Utilisez cette adresse exacte et pas `localhost` : les liens des emails la contiennent, et le cookie de session ne suit pas de `localhost` vers `127.0.0.1` (essayé : connecté sur `localhost`, le lien d'un email, qui pointe vers `127.0.0.1`, renvoie à la connexion). Elle n'est accessible que depuis votre machine. Connectez-vous avec l'un des comptes ci-dessous.

**Sous Linux** (déduit, non essayé : cette documentation a été écrite sous macOS). Le service `app` tourne en `root` avec le dépôt monté dans `/app`, et `vendor/` et `var/` y sont des volumes anonymes ([compose.override.yaml](compose.override.yaml)). Docker peut alors créer ces deux dossiers dans votre copie du dépôt avec `root` pour propriétaire, ce qui gênerait un `composer install` lancé ensuite sur votre machine. Si cela arrive, rendez-les à votre utilisateur (`sudo chown -R "$USER" vendor var`) ou choisissez l'une ou l'autre façon de démarrer, pas les deux dans le même dépôt.

Les emails ne partent pas vraiment : Mailpit les reçoit. Son interface écoute sur un port choisi par Docker :

```bash
docker compose port mailer 8025
```

### Les comptes de démonstration

Tous ont le même mot de passe, `motdepasse`, réservé au développement.

| Compte | Nom | Rôle |
|---|---|---|
| `alice@example.com` | Alice Martin | membre |
| `bob@example.com` | Bob Lefèvre | membre |
| `chloe@example.com` | Chloé Durand | agent |
| `david@example.com` | David Moreau | agent |
| `emma@example.com` | Emma Laurent | responsable |

Un membre ne voit que ses propres tickets. Un agent et un responsable voient tous les tickets. Voir [la fiche 3](docs/formations/03-gardes-et-voters.md) pour ce que chacun peut faire.

### Essayer

1. Connectez-vous comme `chloe@example.com` : la liste montre tous les tickets. Ouvrez un ticket « Nouveau » et cliquez sur « Prendre le ticket ».
2. Ouvrez Mailpit : un email est arrivé pour le demandeur. Il part du worker, quelques secondes après le clic.
3. Connectez-vous comme le demandeur (par exemple `alice@example.com`) : la page du ticket montre l'historique, mais aucune action pour l'instant (le ticket est « En cours »). « Répondre » n'apparaît qu'après une question de l'agent (« Poser une question »), « Rouvrir le ticket » qu'après une résolution.
4. Connectez-vous comme `emma@example.com` (responsable), ouvrez une nouvelle demande, puis ouvrez-la : aucune action « Prendre le ticket », même pour une responsable, car c'est son propre ticket ; seule « Annuler la demande » est proposée.

### Les tests

Les tests utilisent une autre base, `app_test`, qui n'existe pas au départ. On la crée et on la migre une fois :

```bash
docker compose exec app php bin/console doctrine:database:create --env=test --if-not-exists
docker compose exec app php bin/console doctrine:migrations:migrate --env=test --no-interaction
docker compose exec app php bin/phpunit
```

Sans cette base, les tests échouent avec `database "app_test" does not exist`.

### Arrêter

```bash
docker compose down
```

`docker compose down -v` supprime en plus la base : les données de démonstration sont à recharger.

## Démarrage avec la Symfony CLI

Ici, PHP tourne sur votre machine. Docker ne sert qu'à la base et à Mailpit.

```bash
composer install
docker compose up -d --wait database mailer
symfony console doctrine:migrations:migrate --no-interaction
symfony console doctrine:fixtures:load --no-interaction
symfony serve -d
symfony console messenger:consume async -vv
```

Utilisez **`symfony console`** et **`symfony php`**, et non `php bin/console` : la Symfony CLI trouve les ports que Docker a choisis pour la base et Mailpit, et les donne à l'application (`DATABASE_URL`, `MAILER_DSN`). Sans elle, `bin/console` lit `DATABASE_URL` dans [.env](.env), dont le port (5499) n'est celui d'aucune base : la commande échoue au lieu de parler à la base d'un autre projet.

`symfony server:status` donne l'adresse du site : lors du contrôle de ce guide, `https://127.0.0.1:8000` ; le schéma et le port dépendent de votre installation. La Symfony CLI donne aussi `DEFAULT_URI`, le début des liens des emails : ils mènent au site qu'elle sert. La dernière commande lance le worker dans ce terminal ; arrêtez-la avec `Ctrl+C`. Si le service `worker` de Docker tourne aussi, c'est lui qui prendrait les messages : `docker compose stop worker`. Les tests :

```bash
symfony console doctrine:database:create --env=test --if-not-exists
symfony console doctrine:migrations:migrate --env=test --no-interaction
symfony php bin/phpunit
```

Pour arrêter : `symfony server:stop`, puis `docker compose down`.

## L'image publiée

Après chaque fusion sur `main`, la CI publie l'image sur GHCR :

```bash
docker pull ghcr.io/baptistedev-fullstack/symfony-junior-plus-plus-nv3:dev
```

Elle porte les étiquettes `dev` et `sha-<commit>`, jamais `latest` : **c'est une image de formation (de développement), pas une image de production**. Elle contient les outils de développement, les fichiers `.env` du dépôt (dont le secret de développement) et les tests. Elle tourne sans `root` et refuse de démarrer en production avec le secret du dépôt. Voir [docs/docker.md](docs/docker.md#une-image-de-développement-pas-de-production).

## Ce que fait l'application

| Route | Méthodes | Chemin | Rôle |
|---|---|---|---|
| `app_home` | `GET` | `/` | Mène à la liste des tickets |
| `app_login` | `GET`, `POST` | `/connexion` | Le formulaire de connexion, et son envoi |
| `app_logout` | `POST` | `/deconnexion` | La déconnexion |
| `app_ticket_index` | `GET` | `/tickets` | La liste des tickets visibles, filtrée par `?etat=` et paginée par `?page=` |
| `app_ticket_new` | `GET`, `POST` | `/tickets/nouveau` | Ouvrir un ticket |
| `app_ticket_show` | `GET` | `/tickets/{id}` | Un ticket : ses informations, ses actions possibles, son historique |
| `app_ticket_transition` | `POST` | `/tickets/{id}/{transition}` | Faire une transition (`take`, `ask`, `answer`, `resolve`, `reopen`, `close`, `cancel`) |

Un test, [DocsConsistencyTest](tests/Docs/DocsConsistencyTest.php), compare ce tableau au routeur (`php bin/console debug:router`). La route interne `_preview_error` n'est pas listée.

Le parcours d'un ticket est dessiné dans [docs/diagramme.md](docs/diagramme.md), avec le tableau des sept transitions : le diagramme est la sortie de `workflow:dump`, et un test échoue s'il s'écarte du code.

## Les contrôles de qualité

```bash
php bin/phpunit
php bin/console cache:warmup --env=test
vendor/bin/phpstan analyse --memory-limit=512M
vendor/bin/php-cs-fixer check
```

Dans l'ordre : lancer les tests, préparer le cache de test que PHPStan lit, chercher des erreurs dans le code sans l'exécuter, vérifier la mise en forme. Avec Docker, ajoutez `docker compose exec app` devant chaque commande.

La couverture demande l'extension `pcov`, présente dans l'image Docker :

```bash
docker compose exec app php bin/phpunit --coverage-clover var/coverage/clover.xml
docker compose exec app php tests/verifier-couverture.php var/coverage/clover.xml 90
```

Un script joue le **parcours réel** d'un ticket sur l'image construite, en production :

```bash
bash tests/verifier-tickets.sh
```

Il construit l'image, lance sa propre pile Docker (un projet Compose à part, jamais celui du développement), puis essaie : la connexion, et le fait que douze connexions réussies de suite ne sont pas freinées (le blocage du sixième échec est testé par `LoginTest`, pas par le script), dix prises simultanées du même ticket par dix sessions (une seule gagne), l'email compté dans Mailpit, un refus suivi d'une requête réussie, le worker arrêté puis relancé, Mailpit arrêté puis relancé. Il supprime tout à la fin, même sur Ctrl+C. Il dure environ deux minutes et demie. Voir [la fiche 8](docs/formations/08-tester-un-processus.md).

## Limites connues

Elles sont assumées à ce niveau. Chacune renvoie à l'endroit où elle est expliquée.

**Les tickets :**

- **Un double clic sur « Envoyer » à l'ouverture peut créer deux tickets.** Le verrou protège les changements d'état d'un ticket qui existe, pas sa création. Voir [la fiche 5](docs/formations/05-transaction-et-verrou.md#le-double-clic-à-louverture).
- **Le commentaire tapé est perdu après un refus** (ticket changé entre-temps, texte refusé par le serveur, jeton expiré) : la page recharge sans lui. Voir [la fiche 5](docs/formations/05-transaction-et-verrou.md#le-commentaire-tapé-et-un-refus).
- **Aucun email n'est envoyé à l'ouverture d'un ticket** : il n'y a pas de transition, donc personne n'est prévenu qu'une demande attend un agent. Voir [la fiche 7](docs/formations/07-notifications.md#aucun-email-à-louverture).
- **Un ticket en attente ne sort de cet état que par la réponse du demandeur** ; ni l'agent ni un responsable ne peuvent le relancer, le résoudre ou le clore. Lu dans le code, voir [la fiche 1](docs/formations/01-machine-a-etats.md#un-ticket-en-attente-ne-se-relance-pas).
- **Quand un responsable clôt un ticket, le demandeur n'est pas prévenu** : l'email va à l'agent. Et un ticket clos ne peut pas être rouvert (`reopen` ne part que de `resolved`). Voir [la fiche 7](docs/formations/07-notifications.md#le-demandeur-nest-pas-prévenu-dune-clôture).

**L'historique :**

- **Un administrateur de la base peut modifier l'historique.** L'application n'en corrige et n'en supprime aucune ligne, mais PostgreSQL ne l'interdit pas. Voir [la fiche 6](docs/formations/06-journal-d-audit.md#la-limite-du-journal).

**Les emails :**

- **Un email peut partir deux fois** si le worker est tué entre l'envoi et l'acquittement du message. Déduit du code (le `Worker` acquitte après le handler, `redeliver_timeout` de 3 600 s dans `Connection.php`), non reproduit : aucun worker n'a été tué pour l'essai. Voir [la fiche 7](docs/formations/07-notifications.md#un-email-peut-partir-deux-fois).
- **La limite d'envoi est comptée par conteneur** : avec plusieurs workers dans des conteneurs différents, chacun a son compteur. Déduit de la configuration (`cache.rate_limiter` sur fichiers, `LOCK_DSN=flock`, un volume `var/` par conteneur), non reproduit : `--scale worker=2` n'a pas été essayé. Voir [la fiche 7](docs/formations/07-notifications.md#la-limite-des-envois).

**L'image et la CI :**

- **L'image publiée n'est pas une image de production** : outils de développement, fichiers `.env` du dépôt, HTTP simple. Voir [docs/docker.md](docs/docker.md#une-image-de-développement-pas-de-production). L'image de production arrive à un niveau suivant.
- **Le job `publish` reconstruit l'image** au lieu d'envoyer celle que le job `docker` a testée. Voir [docs/ci-cd.md](docs/ci-cd.md#la-limite-de-la-publication).

## Documentation

| Document | Contenu |
|---|---|
| [docs/formations/index.md](docs/formations/index.md) | L'ordre de lecture et le parcours d'un clic sur « Prendre le ticket », fichier par fichier |
| [1. La machine à états](docs/formations/01-machine-a-etats.md) | Workflow contre machine à états, et pourquoi pas un `enum` avec `match` |
| [2. `#[AsWorkflow]` et le YAML](docs/formations/02-as-workflow-et-yaml.md) | Les attributs de Symfony 8.2, l'équivalent YAML complet, la preuve qu'ils décrivent la même chose |
| [3. Les gardes et les voters](docs/formations/03-gardes-et-voters.md) | Qui peut quoi, une seule raison de refus, `Member::is()` |
| [4. Les événements et les écouteurs](docs/formations/04-evenements-et-ecouteurs.md) | L'ordre des événements, `before` / `after`, `!workflow.announce`, le répartiteur compilé |
| [5. La transaction et le verrou](docs/formations/05-transaction-et-verrou.md) | La course montrée puis réglée, l'EntityManager fermé |
| [6. Le journal d'audit](docs/formations/06-journal-d-audit.md) | Ce qui est écrit, pourquoi dans la même transaction, la limite |
| [7. Les notifications](docs/formations/07-notifications.md) | Messenger, nouvelles tentatives, limite d'envoi, double envoi possible |
| [8. Tester un processus](docs/formations/08-tester-un-processus.md) | La matrice de 252 cas, la course, le parcours réel, la doc testée |
| [docs/diagramme.md](docs/diagramme.md) | Le diagramme des états et le tableau des transitions |
| [docs/arborescence.md](docs/arborescence.md) | Chaque dossier et fichier du projet |
| [docs/base-de-donnees.md](docs/base-de-donnees.md) | Les tables, les relations, les données de démonstration |
| [docs/versions.md](docs/versions.md) | PHP, Symfony, chaque paquet et chaque image |
| [docs/docker.md](docs/docker.md) | Les conteneurs, l'ordre de démarrage, l'image de développement |
| [docs/ci-cd.md](docs/ci-cd.md) | Chaque étape de la CI, et la publication sur GHCR |

## Navigation dans le parcours

- Niveau précédent : [symfony-junior-plus-plus-nv2](https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv2), un agrégateur météo qui appelle d'autres API.
- Niveau suivant : `symfony-junior-plus-plus-nv4` (à venir).

## Licence

MIT, voir [LICENSE](LICENSE).
