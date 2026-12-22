# La CI et la publication

La chaîne tient dans un seul fichier, [.github/workflows/ci.yml](../.github/workflows/ci.yml), et trois jobs. Elle se déclenche sur chaque pull request, et sur chaque push vers `main`.

```text
quality ─┐
         ├──> publish   (seulement après un push sur main)
docker  ─┘
```

`quality` et `docker` tournent en parallèle. `publish` n'existe que sur `main`, et seulement si les deux sont verts (`needs: [quality, docker]`).

**Ce qui a été essayé ici.** Avant la première publication, chaque commande de chaque étape a été lancée **à la main**, dans le conteneur `app` du développement, avec les mêmes arguments que ceux du fichier : le tableau ci-dessous donne ce qui a été vu. Un runner GitHub installe PHP par `setup-php` et non par l'image Docker : les versions d'extensions peuvent y différer.

## Le job `quality` : le code

| Étape | Commande | Ce qu'elle attrape | Vu à la main |
|---|---|---|---|
| Valider | `composer validate --strict` | un `composer.json` mal formé | `./composer.json is valid` |
| Linter YAML | `php bin/console lint:yaml config` | une erreur de syntaxe dans la configuration | tous valides |
| Linter Twig | `php bin/console lint:twig templates` | une erreur de syntaxe dans un gabarit | tous valides |
| Linter le conteneur | `php bin/console lint:container` | un service dont les arguments ne correspondent pas à leur type | OK |
| Style | `vendor/bin/php-cs-fixer fix --dry-run --diff` | un fichier mal formaté (sans le corriger) | aucun fichier à corriger |
| Chauffer le cache de test | `APP_ENV=test php bin/console cache:warmup` | construit le conteneur que PHPStan lit | OK |
| Analyse | `vendor/bin/phpstan analyse --no-progress --memory-limit=512M` | des types faux, des méthodes inexistantes (niveau 8) | No errors |
| Base de test | `doctrine:database:create --env=test --if-not-exists`, puis `doctrine:migrations:migrate --env=test --no-interaction` | la base `app_test` | créée, migrée |
| Schéma | `php bin/console doctrine:schema:validate --env=test` | un écart entre les entités et la vraie base | « in sync » |
| Tests | `php bin/phpunit --coverage-clover var/coverage/clover.xml` | tout ce qui précède dans la [fiche 8](formations/08-tester-un-processus.md) | tous verts, sans avertissement ni dépréciation (603 tests) |
| Seuil | `php tests/verifier-couverture.php var/coverage/clover.xml 90` | une couverture sous 90 % | 408 lignes couvertes sur 433, soit 94,23 %. Mesuré dans une image `php:8.5-cli` avec le `php.ini` de production et `zend.assertions=1`, c'est-à-dire la configuration de la CI ; pas encore relevé sur le runner GitHub pour ce niveau de code |
| Audit | `composer audit` | une faille connue dans une dépendance | « No security vulnerability advisories found. » |

Quelques choix à lire dans le fichier :

- **`bash -eo pipefail`** (`defaults.run.shell: bash`) : une commande qui échoue au milieu d'un tube fait échouer l'étape ; le défaut, `bash -e`, l'ignorerait.
- **PHP 8.5 par `setup-php`, extensions listées** : `extensions: none, …` retire toutes les extensions que l'image du runner charge d'office (Redis en tête), puis ne remet que celles dont le projet a besoin. Une étape vérifie ensuite que ni `redis`, ni `apcu`, ni `memcached`, ni `xdebug` ne sont chargées et que `pcov`, `pdo_pgsql`, `pcntl` et `intl` le sont. `pcntl` sert au test de concurrence, qui lance de vrais processus.
- **PostgreSQL en service**, épinglé par digest, **le même que celui de `compose.yaml`** : un test compare les deux.
- **Les actions sont épinglées par le SHA de leur commit**, avec la version en commentaire ([versions.md](versions.md)) : une étiquette peut être déplacée, un SHA non.
- **`persist-credentials: false`** à l'extraction, et `permissions: contents: read` pour tout le fichier : le jeton n'a aucun droit d'écriture, sauf dans `publish`.
- **La couverture** vient de `pcov`, plus rapide que Xdebug. Le seuil de 90 % est contrôlé par [tests/verifier-couverture.php](../tests/verifier-couverture.php), qui lit le fichier `clover.xml` et échoue sous le seuil.
- **Les assertions sont activées** (`ini-values: zend.assertions=1`). Le `php.ini` de production que `setup-php` installe met `zend.assertions` à -1 : les `assert()` du code ne s'exécutent pas, et leurs lignes comptent comme non couvertes. C'était la cause de l'écart de la première exécution (380 lignes sur 418, soit 90,91 %, sur le runner ; 386 sur 418, soit 92,34 %, dans le conteneur, où les assertions sont actives). Reproduit en local dans une image `php:8.5-cli` : 380 sur 418 avec `php.ini-production`, 386 sur 418 sans `php.ini` (assertions actives). Le réglage vaut pour tout PHP du job (Composer, PHPStan, PHP CS Fixer, le code de `vendor/`, les processus du test de concurrence), comme dans le conteneur de développement, et l'étape « Vérifier les extensions chargées » échoue si `zend.assertions` ne vaut pas 1. Les six lignes en cause sont les `\assert()` de `TicketController`, `Member`, `TicketAssignment`, `TicketGuard`, `TicketHistory` et `TicketNotifier`.

## Le job `docker` : l'image et le parcours réel

1. `docker compose up -d --build --wait database app mailer` : construit l'image et démarre la base, le site et Mailpit, comme dans le [README](../README.md) (avec le `compose.override.yaml` du développement).
2. La base de test est créée et migrée **dans le conteneur**.
3. `docker compose exec -T app php bin/phpunit` : **toute la suite**, dans le conteneur, avec le vrai verrou PostgreSQL du test de concurrence.
4. `bash tests/verifier-tickets.sh` : la **même image** en mode production, dans un projet Compose à elle ([fiche 8](formations/08-tester-un-processus.md#le-parcours-réel)).
5. En cas d'échec, les journaux des conteneurs ; dans tous les cas, `docker compose down -v`.

Le worker n'est **pas** démarré ici : c'est `verifier-tickets.sh` qui lance le sien, après les migrations.

## Le job `publish` : GHCR

Après un push sur `main` et deux jobs verts, `publish` construit l'image et l'envoie sur le registre de GitHub (GHCR) sous deux étiquettes : `sha-` suivi des sept premiers caractères du commit, et `dev`. **Jamais `latest`** : c'est une image de formation (dev), pas une image de production, et son étiquette et sa description le disent.

C'est le **seul job qui écrit** (`packages: write`). Deux autres précautions : `concurrency: group: publish, cancel-in-progress: false` (deux push rapprochés ne finissent pas dans le désordre, et un envoi en cours n'est pas interrompu) et un `docker logout` final.

### La limite de la publication

`publish` **reconstruit** l'image (`docker build`) au lieu d'envoyer celle que `docker` a construite et testée. Le job `docker` construit son image avec `docker compose` sur un autre runner, qui disparaît à la fin. Le `Dockerfile` et la base (épinglée par digest) sont les mêmes ; `composer.lock` fixe les paquets PHP. Mais rien ne **prouve** que les deux constructions donnent la même image : `install-php-extensions` installe des extensions dont la version n'est pas épinglée, et la reconstruction a lieu plus tard. Une image publiée est donc **très probablement** celle qui a passé les tests, sans en avoir la garantie.

Pour l'avoir, il faudrait construire une fois, envoyer l'image (par digest) vers le registre ou la passer d'un job à l'autre, tester **ce digest**, et ne publier que lui. Ce niveau ne le fait pas.

## Ce que la CI ne fait pas

- Elle ne lance **pas** de test sur plusieurs versions de PHP : une seule, `8.5`, qui reçoit la dernière version de cette branche.
- Elle n'analyse pas l'image elle-même (pas de recherche de failles dans l'image).
- Elle ne déploie rien : l'image `dev` est une image de formation.
