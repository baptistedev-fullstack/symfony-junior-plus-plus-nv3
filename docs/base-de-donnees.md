# La base de données

PostgreSQL 16 (voir [versions.md](versions.md)), avec cinq tables. Quatre viennent d'**une seule migration**, [Version20261222091517.php](../src/Migrations/Version20261222091517.php), créée par `make:migration` ; la cinquième, `doctrine_migration_versions`, est tenue par Doctrine pour savoir quelles migrations ont été jouées.

| Table | Rôle |
|---|---|
| `member` | les personnes qui se connectent |
| `ticket` | les demandes |
| `ticket_event` | l'historique : une ligne par changement d'état ([fiche 6](formations/06-journal-d-audit.md)) |
| `messenger_messages` | la file des emails et celle des échecs ([fiche 7](formations/07-notifications.md)) |
| `doctrine_migration_versions` | les migrations déjà jouées |

## Les relations

```mermaid
erDiagram
    member ||--o{ ticket : "demande (requester_id)"
    member |o--o{ ticket : "suit (agent_id)"
    ticket ||--o{ ticket_event : "a pour historique"
    member ||--o{ ticket_event : "agit (actor_id)"
```

Un ticket a **un demandeur** (obligatoire) et **au plus un agent** (vide tant que personne ne l'a pris). Une ligne d'historique a **un ticket** et **un acteur**, tous deux obligatoires. Toutes les clés étrangères pointent vers `member(id)` ou `ticket(id)` sans suppression en cascade : on ne supprime pas un membre ou un ticket qui a un historique.

## Les tables, colonne par colonne

Ce qui suit est la sortie de `\d` dans `psql` sur une base migrée.

### `member`

| Colonne | Type | Remarque |
|---|---|---|
| `id` | entier, identité | |
| `email` | `varchar(180)`, **unique** (`uniq_identifier_email`) | l'identifiant de connexion |
| `display_name` | `varchar(80)` | |
| `roles` | `json` | `[]`, `["ROLE_AGENT"]` ou `["ROLE_MANAGER"]` ; `ROLE_USER` s'ajoute à l'exécution |
| `password` | `varchar(255)` | le mot de passe **haché**, jamais en clair |

### `ticket`

| Colonne | Type | Remarque |
|---|---|---|
| `id` | entier, identité | |
| `status` | `varchar(20)` | le code de l'état : `new`, `open`, `waiting`, `resolved`, `closed`, `cancelled`. C'est la propriété que le workflow lit et écrit ([fiche 1](formations/01-machine-a-etats.md)) |
| `created_at` | `timestamp(0)` sans fuseau, indexée | UTC |
| `title` | `varchar(120)` | |
| `description` | `text` | |
| `requester_id` | entier, obligatoire, indexé | le demandeur |
| `agent_id` | entier, **peut être vide**, indexé | l'agent qui a pris le ticket |

`status` est une chaîne et non un type énuméré de PostgreSQL : l'énumération PHP `TicketStatus` en est la seule référence ; ajouter un état ne demande donc pas de migration de type.

### `ticket_event`

| Colonne | Type | Remarque |
|---|---|---|
| `id` | `uuid` | version 7, créé par PHP avant l'enregistrement |
| `ticket_id`, `actor_id` | entiers, obligatoires, indexés | |
| `transition` | `varchar(20)` | `take`, `ask`… |
| `from_status`, `to_status` | `varchar(20)` | |
| `comment` | `text`, peut être vide | |
| `occurred_at` | `timestamp(0)` sans fuseau | UTC |

### `messenger_messages`

La table que Messenger attend pour son transport Doctrine : le message sérialisé (`body`), ses en-têtes, le nom de la file (`queue_name` : `default` pour `async`, `failed` pour les échecs), `available_at` (pas avant), `delivered_at` (pris par un worker, pas encore acquitté). **Elle vient d'une migration** (`auto_setup=0` dans `.env`) : sans elle, le worker s'arrête.

## Les données de démonstration

[AppFixtures](../src/DataFixtures/AppFixtures.php) charge **5 membres, 11 tickets et 20 lignes d'historique**, sans hasard : deux chargements donnent les mêmes données. Chaque historique est écrit transition par transition et mène à l'état du ticket.

| Compte | Rôle |
|---|---|
| `alice@example.com`, `bob@example.com` | membres |
| `chloe@example.com`, `david@example.com` | agents |
| `emma@example.com` | responsable |

Le mot de passe commun est `motdepasse` (voir le [README](../README.md)).

Les 11 tickets sont répartis ainsi : 2 `new`, 4 `open`, 2 `waiting`, 1 `resolved`, 1 `closed`, 1 `cancelled`.

Pour le vérifier, une fois la base migrée et les données chargées (voir le [README](../README.md)) :

```bash
docker compose exec database psql -U app -d app -c "SELECT status, count(*) FROM ticket GROUP BY status ORDER BY status"
docker compose exec database psql -U app -d app -c "SELECT count(*) FROM ticket_event"
```

Ces commandes ne modifient rien : elles lisent. Elles donnent ces nombres tant que personne n'a fait d'action sur un ticket : chaque action ajoute une ligne et change un état.

## Deux bases : développement et test

Les tests utilisent une **autre base**, `app_test` (le nom de la base du développement avec le suffixe `_test`, réglé par `dbname_suffix` dans [doctrine.yaml](../config/packages/doctrine.yaml), pour l'environnement `test` seulement). Elle n'existe pas au départ : les tests donnent « database "app_test" does not exist » tant qu'on ne l'a pas créée et migrée (voir le [README](../README.md)). Chaque test tourne dans une transaction que le bundle `dama/doctrine-test-bundle` annule à la fin : chaque test repart de l'état de la base avant lui. Le test de concurrence, qui lance de vrais processus, écrit ses données hors de cette transaction et les supprime lui-même.

## Les migrations

```bash
docker compose exec app php bin/console doctrine:migrations:migrate --no-interaction
docker compose exec app php bin/console doctrine:migrations:status
```

`make:migration` compare les entités à la base et écrit la différence en SQL ; on lit toujours le fichier avant de le jouer. Une migration déjà jouée ne se modifie pas : on en crée une nouvelle.
