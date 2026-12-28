# Docker

Le projet se lance avec `docker compose`. Cette page explique ce que `compose.yaml` démarre, **dans quel ordre**, et ce que cette image est (et n'est pas).

## Une image de développement, pas de production

L'image construite par le [Dockerfile](../Dockerfile) est une **image de formation, de développement**. Elle contient les dépendances de développement (PHPUnit, PHPStan, les fixtures, pcov), les valeurs de `.env` et de `.env.dev` (dont l'`APP_SECRET` de développement, public) et les tests. Le Dockerfile le dit en tête et dans l'étiquette de l'image (`org.opencontainers.image.description`).

Elle sert au site et au worker : la même image, construite une fois. Pour la production, il faudrait une image en plusieurs étapes, sans dépendances de développement ni secret : c'est un niveau suivant. En attendant, `docker/entrypoint.sh` refuse de démarrer en `APP_ENV=prod` si `APP_SECRET` manque ou vaut la valeur de développement du dépôt (`docker/verifier-secrets-prod.php`), puis chauffe le cache : un conteneur de production qui ne compile pas s'arrête tout de suite, avec l'erreur.

## Les quatre services

| Service | Image | Rôle | Port |
|---|---|---|---|
| `app` | construite par le Dockerfile (FrankenPHP, PHP 8.5) | le site | `127.0.0.1:8080`, par `APP_PORT` (`${APP_PORT:-8080}`) |
| `worker` | la même image | envoie les emails mis en file ([fiche 7](formations/07-notifications.md)) | aucun |
| `database` | PostgreSQL 16, épinglée par digest | la base ([base-de-donnees.md](base-de-donnees.md)) | `127.0.0.1`, **choisi par Docker** |
| `mailer` | Mailpit, épinglée par digest | reçoit les emails au lieu de les envoyer | `127.0.0.1`, **choisis par Docker** (SMTP et interface) |

Les ports de la base et de Mailpit sont **choisis librement par Docker** (`"127.0.0.1::5432"`), pas fixés : ils ne se heurtent à aucune base ni aucun Mailpit déjà installés sur la machine (les ports habituels 5432, 1025 et 8025 ne sont jamais pris). Pour les connaître :

```bash
docker compose port database 5432
docker compose port mailer 8025
```

Docker en choisit un autre à chaque redémarrage du service : on redemande l'adresse.

Tous les ports sont publiés sur `127.0.0.1` seulement : rien n'est joignable depuis un autre poste du réseau.

## L'ordre de démarrage

```bash
docker compose up -d --build --wait database app mailer
docker compose exec app php bin/console doctrine:migrations:migrate --no-interaction
docker compose up -d --wait worker
```

1. **La base, le site, Mailpit.** `--wait` attend que chaque service soit démarré et, quand il a un contrôle de santé, sain (celui de la base est `pg_isready`).
2. **Les migrations.** Elles créent les cinq tables, dont `messenger_messages`.
3. **Le worker, en dernier.** Il consomme la file `async`, donc il lit `messenger_messages` : **sans cette table, il s'arrête**. Son contrôle de santé appelle `messenger:stats async`, qui échoue tant que la table manque.

Mesuré : lancer `docker compose up -d --wait worker` **avant** les migrations échoue avec `container … is unhealthy`, et le journal du worker dit `SQLSTATE[42P01]: Undefined table: 7 ERROR: relation "messenger_messages" does not exist`. Docker le relance (`restart: unless-stopped`), il retombe, et recommence : on l'arrête (`docker compose stop worker`), on migre, puis on le démarre. Le `compose.yaml` le dit en commentaire du service.

Le worker **garde l'ancien code en mémoire** : après une modification du code, `docker compose restart worker`.

## Les données de démonstration

```bash
docker compose exec app php bin/console doctrine:fixtures:load --no-interaction
```

Cette commande **vide** la base avant de charger : jamais sur des données qu'on veut garder.

## La base de test

Les tests utilisent une autre base, `app_test`. Elle n'existe pas au départ : sans elle, `php bin/phpunit` échoue avec `database "app_test" does not exist`. On la crée et on la migre une fois :

```bash
docker compose exec app php bin/console doctrine:database:create --env=test --if-not-exists
docker compose exec app php bin/console doctrine:migrations:migrate --env=test --no-interaction
docker compose exec app php bin/phpunit
```

## Le développement : le code est monté

[compose.override.yaml](../compose.override.yaml), chargé automatiquement par `docker compose`, monte le dossier du projet dans `/app` : une modification se voit sans reconstruire l'image. Trois choses en découlent :

- le conteneur `app` tourne en **root**, seulement dans ce fichier : le code monté appartient à l'utilisateur de la machine, et un utilisateur sans privilège ne pourrait pas écrire `var/` ;
- `/app/vendor` et `/app/var` sont des **volumes à part, un par conteneur** : un cache partagé serait effacé sous les pieds du worker par un `cache:clear` lancé ailleurs. Conséquence, déduite de ces volumes et non reproduite avec plusieurs workers : la limite d'envoi des emails est comptée par conteneur ([fiche 7](formations/07-notifications.md#la-limite-des-envois)) ;
- `tests/verifier-tickets.sh` **ne charge pas** ce fichier : il lance l'image telle qu'elle est construite (voir [ci-cd.md](ci-cd.md)).

## Ce que le Dockerfile fait

- **Base** : `dunglas/frankenphp`, **épinglée par digest** : une étiquette peut être repoussée, et l'image publiée par la CI serait alors construite sur une autre base que celle des contrôles ([versions.md](versions.md)).
- **Extensions PHP** : `intl` (dates en français), `zip` (Composer), `pdo_pgsql`, `pcntl` (d'après le commentaire du Dockerfile, non mesuré ici : sans elle le worker ne reçoit pas le signal d'arrêt, et Docker le tue au bout de 10 secondes), `pcov` (couverture des tests).
- **Utilisateur** : `app`, sans privilège ; le binaire FrankenPHP a le droit d'écouter sur le port 80.
- **`SERVER_NAME=:80`** : HTTP simple, pour n'importe quel nom de domaine. L'image est jointe directement, sans proxy ni HTTPS.
- **Entrée** : `docker/entrypoint.sh` (secret contrôlé, cache chauffé), puis l'entrée d'origine de FrankenPHP.

## Arrêter et nettoyer

```bash
docker compose stop          # arrête, garde les données
docker compose down          # supprime les conteneurs, garde la base
docker compose down -v       # supprime aussi la base et les caches : tout est à refaire
```

Un volume supprimé ne se récupère pas : `down -v` efface la base de démonstration.

## L'hôte est contrôlé

Le site n'écoute que sur votre machine (`127.0.0.1`). Cela ne suffit pas : votre navigateur est aussi sur votre machine, et il ouvre des pages venues d'ailleurs.

Une page piégée, sur `pirate.example`, peut changer l'adresse de son propre nom pour `127.0.0.1`. Le navigateur croit rester sur `pirate.example`, mais il parle maintenant à votre site, et la page peut lire ses réponses. Cette attaque s'appelle le **DNS rebinding**.

La défense est simple. Le navigateur écrit dans l'en-tête `Host` le nom qu'il croit visiter. Le fichier [.env](../.env) donne la liste des noms acceptés, et Symfony répond par une erreur 400 à tous les autres :

```dotenv
SYMFONY_TRUSTED_HOSTS='^localhost$,^127\.0\.0\.1$'
```

Chaque nom est une expression régulière : `^` marque le début, `$` la fin, et `\.` un vrai point. Sans `^` ni `$`, `localhost.pirate.example` serait accepté. [TrustedHostsTest](../tests/TrustedHostsTest.php) l'essaie.

Pour voir la différence, quand le site tourne :

```bash
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8080/connexion
curl -s -o /dev/null -w '%{http_code}\n' -H 'Host: pirate.example' http://127.0.0.1:8080/connexion
```

La seconde commande affiche 400. Pour servir le site sous un autre nom, ajoutez ce nom à la variable.
