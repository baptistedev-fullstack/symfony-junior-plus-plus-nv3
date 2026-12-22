# 8. Tester un processus

## Ce que c'est

Tester un processus (un parcours qui traverse plusieurs états, plusieurs personnes et plusieurs composants) demande autre chose que tester une fonction. Ce qui peut casser est entre les pièces : un droit qui dépend de l'état, un email qui dépend de l'historique, une course entre deux personnes. Ce niveau le teste par **couches**, chacune voyant ce que la précédente ne voit pas.

## Pourquoi ça existe

Chaque couche a un angle mort :

| Couche | Ce qu'elle prouve | Ce qu'elle ne voit pas |
|---|---|---|
| **La matrice** (`TransitionMatrixTest`) | qui peut faire quoi, dans quel état | la base, l'historique, les emails |
| **Le bureau** (`TicketDeskTest`, base réelle) | l'état, l'historique et le message en file ensemble, l'annulation de tout en cas de panne | deux personnes en même temps |
| **Deux vrais processus** (`TicketDeskConcurrencyTest`) | le verrou | FrankenPHP, la session, le worker |
| **Les pages** (`WebTestCase`) | les formulaires, le jeton CSRF, les redirections, l'échappement | un vrai serveur, de vraies sessions |
| **Le parcours réel** (`tests/verifier-tickets.sh`) | l'image de production, de vraies sessions, dix prises simultanées, de vraies pannes | la précision d'un cas isolé |
| **La documentation** (`tests/Docs/`) | que ce qui est écrit correspond à ce qui existe | tout le reste |

Une seule couche donne confiance à tort. Des cas isolés qui passent ne disent rien d'une course ; une course qui passe ne dit rien des 288 combinaisons de droits.

## Où le voir dans ce projet

- [tests/Ticket/TransitionMatrixTest.php](../../tests/Ticket/TransitionMatrixTest.php) : la matrice.
- [tests/Ticket/TicketDeskTest.php](../../tests/Ticket/TicketDeskTest.php), [DeskTestCase.php](../../tests/Ticket/DeskTestCase.php) et [FailureSwitch.php](../../tests/Ticket/FailureSwitch.php) : le bureau et la panne à la demande.
- [tests/Ticket/TicketDeskConcurrencyTest.php](../../tests/Ticket/TicketDeskConcurrencyTest.php) : la course ([fiche 5](05-transaction-et-verrou.md)).
- [tests/verifier-tickets.sh](../../tests/verifier-tickets.sh) : le parcours réel.
- [tests/Docs/DocsConsistencyTest.php](../../tests/Docs/DocsConsistencyTest.php) et [DiagramTest.php](../../tests/Docs/DiagramTest.php) : la documentation.

## Comment lire ce code

### La matrice : 288 cas

```php
foreach (TicketStatus::cases() as $status) {
    foreach (['take', 'ask', 'answer', 'resume', 'resolve', 'reopen', 'close', 'cancel'] as $transition) {
        foreach (self::PROFILES as $profile) {
            yield \sprintf('%s, %s, %s', $status->value, $transition, $profile) => [$status, $transition, $profile];
        }
    }
}
```

6 états, 8 transitions, 6 profils : **288 cas**. Les profils sont le demandeur, un autre membre, l'agent du ticket, un autre agent, un responsable, et un responsable qui est lui-même le demandeur. Un seul test vérifie chacun de ces cas : `can()` doit répondre exactement ce que la liste dit.

La liste est écrite **à la main et en dur** : `ALLOWED` contient **18 cas permis** (`take` 3, `ask` 2, `answer` 2, `resume` 2, `resolve` 2, `reopen` 2, `close` 3, `cancel` 2). **Tous les autres, 270, doivent être refusés.** Le test ne lit pas le voter pour savoir ce qui est permis : il compare le code à une liste écrite avant lui. Un test qui calculerait le résultat attendu avec la même logique que le code ne pourrait jamais échouer.

Un second test, `testThereAreTwoHundredEightyEightCasesAndEighteenAllowed`, garde les chiffres : si on ajoute un état ou un profil sans mettre la liste à jour, il le dit.

Deux autres jeux de cas vont plus loin que oui ou non :

- **la raison exacte** de chacun des refus qui comptent (`testRefusalReasonIsExact`) : une seule raison, avec le bon message et le bon code (`denied` ou `own_ticket`) ;
- **le mauvais état** : `testWrongStatusIsBlockedByTheMarkingNotByTheRights` vérifie qu'annuler un ticket déjà clos est bloqué par l'état (`BLOCKED_BY_MARKING`), pas par un droit.

### Ce que la matrice ne peut pas voir

Elle construit des membres **non enregistrés**, partagés entre le ticket et la session : les mêmes objets en mémoire. C'est justement ce qui l'a empêchée de voir l'erreur de `===` de [la fiche 3](03-gardes-et-voters.md). Un test sur la vraie base, avec le gestionnaire vidé entre-temps, était nécessaire (`TicketIdentityTest`).

### Les vraies difficultés rencontrées

Les erreurs 1 à 3 ont été commises en construisant ce niveau, constatées, puis corrigées par un commit (messages de commit en référence). L'erreur 4 a été **observée** en construisant le script, sans être rejouée pour cette fiche. L'erreur 5 a été **prévue** avant d'écrire le script, jamais observée.

1. **Un test de concurrence qui passait sans course.** La version d'origine pouvait réussir sans que les deux processus se croisent : rien ne l'obligeait à constater la course, donc un test vert ne prouvait rien du verrou. Le commit « barrière réelle dans le test de concurrence » ajoute les signaux `READY`, `go`, `release`, et l'obligation de **constater** la course (deux transactions ouvertes en même temps, ou une attente de verrou) avant de valider. Puis un second commit a limité l'attente de verrou aux deux processus du test (par leur numéro de connexion PostgreSQL), parce qu'il comptait une attente de n'importe quelle session de la base.
2. **Un test d'email qui cherchait le mauvais mot.** Les tests d'email cherchaient un libellé qui n'était pas celui de l'email. Le même commit leur fait chercher le bon libellé, l'heure de Paris et le commentaire « 0 » (un vrai commentaire, qu'un test paresseux prendrait pour une absence).
3. **Une étape de CSRF qui utilisait un compte inexistant.** Le contrôle « la connexion sans en-tête `Origin` est refusée » devait prouver que l'absence d'`Origin` explique le refus. Avec un compte qui n'existe pas, le refus pouvait venir du compte. Le commit « prouve le refus sans Origin » utilise un vrai compte et le bon mot de passe : seule l'absence d'`Origin` reste pour expliquer l'échec, et la connexion d'Alice, plus loin, sert de témoin.
4. **`curl --parallel` partage ses cookies.** Pour lancer dix prises en même temps, `curl --parallel` partage son moteur de cookies entre les transferts : une session prendrait la place d'une autre. **Observé** en construisant le script : la requête de Chloé est partie avec la session de David, le jeton a été refusé et le message s'est perdu. **Non rejoué** pour cette fiche. Le script écrit donc le cookie de session **dans l'en-tête** de chaque requête, au lieu de le faire lire par `cookie =`.
5. **Le verrou de session de PHP met les requêtes en file.** Dix requêtes d'une **même** session passent l'une après l'autre : le gestionnaire de sessions natif de PHP (`files`, celui de ce projet) verrouille le fichier de session pendant une requête. Elles ne se croiseraient jamais, et la course n'aurait pas lieu. Cela a été **prévu** avant d'écrire le script, d'où les dix sessions ; ce n'est ni une erreur commise ni une mesure (le comportement du gestionnaire `files` est connu, pas mesuré ici). Le script ouvre donc **dix sessions** : cinq connexions de Chloé et cinq de David.

La leçon des trois premières : **un test qui réussit n'est pas une preuve tant qu'on n'a pas vu qu'il peut échouer.** Pour le test de concurrence, cela a été mesuré dans ce guide : sans verrou il devient rouge (10 fois sur 10), voir [la fiche 5](05-transaction-et-verrou.md).

### Le parcours réel

`tests/verifier-tickets.sh` construit l'image, lance une pile Docker à elle (le projet Compose `junior-plus-plus-nv3-verif`, jamais celui du développement), et joue en mode production : connexions, dix prises simultanées par dix sessions (une seule gagne : une ligne d'historique, un agent, neuf refus), emails comptés dans Mailpit, une clôture par la responsable (deux emails exactement : un pour le demandeur, un pour l'agent, aucun pour la responsable), une reprise sans réponse (le demandeur est prévenu, l'agent ne reçoit rien, et les boutons « Répondre » et « Reprendre sans réponse » ne sont jamais proposés à la même personne), un refus puis la requête suivante servie par le même processus FrankenPHP, le worker arrêté pendant un changement d'état, Mailpit arrêté. Il nettoie tout à la fin, même sur un signal, et vérifie qu'il ne reste rien (le dernier commit de correction corrige deux défauts de ce nettoyage : le message se perdait lors d'un signal, et une panne de Docker passait pour « rien ne reste »).

Il dure environ deux minutes et demie et construit l'image : il tourne dans la CI ([ci-cd.md](../ci-cd.md)), et à la demande avec `bash tests/verifier-tickets.sh`.

### La doc aussi est testée

Une documentation qu'on ne teste pas finit par mentir. Deux fichiers de tests la gardent :

- [DocsConsistencyTest](../../tests/Docs/DocsConsistencyTest.php) : les fichiers prévus existent ; les liens relatifs mènent quelque part ; les ancres existent ; aucun chemin local ni adresse réelle ; les versions de [versions.md](../versions.md) sont celles de `composer.lock`, du Dockerfile, de `compose.yaml` et de la CI ; le tableau des routes du README est celui du routeur ; les comptes de démonstration sont ceux des fixtures ; les commandes du README citent des services qui existent dans `compose.yaml` et dans le bon ordre ; les chiffres de ces fiches (nouvelles tentatives, limite d'envoi, `max_attempts`, 288, 18, 270) sont ceux de la configuration et des tests ; et le **tableau des transitions** de [diagramme.md](../diagramme.md) est celui de la définition réelle (mêmes noms, mêmes états, même ordre, commentaire obligatoire exactement pour les transitions de `TicketDesk::COMMENT_REQUIRED`).
- [DiagramTest](../../tests/Docs/DiagramTest.php) : le diagramme de `docs/diagramme.md` est exactement la sortie de `php bin/console workflow:dump ticket --dump-format=mermaid`.

### Voir les tests de la doc échouer

Un test de documentation est une preuve seulement s'il peut échouer. Essai fait pour ce guide : ajouter à `TicketWorkflow` une neuvième transition, **sans toucher à la documentation** (essai refait avec les huit transitions actuelles, dans une copie jetable du projet).

```php
#[Transition(TicketStatus::Waiting, TicketStatus::Cancelled)]
public const string ABANDON = 'abandon';
```

`php bin/phpunit --filter Docs` donne **trois échecs** :

| Test | Ce qu'il dit |
|---|---|
| `DiagramTest::testDiagramMatchesTheCode` | la sortie de `workflow:dump` a une ligne en plus (la flèche `abandon`, de `place2` vers `place5`) que le diagramme de `docs/diagramme.md` n'a pas |
| `DocsConsistencyTest::testTransitionTableMatchesTheWorkflow` | « Le tableau de docs/diagramme.md doit lister les transitions du workflow, dans l'ordre, avec leurs états » : la définition a `abandon` (de `waiting` vers `cancelled`), le tableau non |
| `DocsConsistencyTest::testTheMatrixFiguresAreTheOnesOfTheTest` | « Failed asserting that 324 is identical to 288 » : avec neuf transitions, la matrice devrait compter 6 x 9 x 6 = 324 cas, et la fiche dit 288 |

Une fois la constante retirée, les quatorze tests repassent. Ce qui ne bouge pas : `TransitionMatrixTest`, qui écrit ses huit transitions en dur, reste vert. C'est son rôle (ne dépendre que de ce que le niveau promet), et c'est la raison pour laquelle le test de la documentation compte le nombre de cas à sa place.

Autres écarts essayés, chacun avec **un seul** test qui échoue :

| On change… | Le test qui échoue |
|---|---|
| `max_retries: 5` en `max_retries: 6` dans `messenger.yaml` | `testDocumentedFiguresMatchTheConfiguration` |
| le nom d'une route dans le tableau du README | `testRoutesTableMatchesTheRouter` |
| un caractère du digest FrankenPHP dans `versions.md` | `testVersionsMatchLockFile` |
| un lien vers un fichier absent | `testRelativeLinksResolve` |
| un lien vers une ancre qui n'existe pas | `testAnchorsPointToAnExistingHeading` |
| un chemin du dossier personnel de la machine dans une page | `testDocsHideLocalPathsAndRealAddresses` |
| la commande du worker avant celle des migrations dans le README | `testReadmeCommandsMatchCompose` |


## À essayer

1. Lancez la matrice : `php bin/phpunit --filter TransitionMatrixTest` (308 tests : les 288 cas, le contrôle des chiffres, les 17 raisons de refus, l'état bloquant et une application réelle).
2. Dans `TicketVoter`, changez une ligne du `match` (par exemple donnez `take` à `$isRequester`) : la matrice échoue sur les cas précis qui changent (mesuré : les trois cas `take` permis, plus le test qui applique réellement la transition).
3. Lancez `php bin/phpunit --filter Docs` ; puis ajoutez une transition à `TicketWorkflow` (voir plus haut) et relancez.
4. Lancez le parcours réel : `bash tests/verifier-tickets.sh` (Docker doit tourner, la machine doit pouvoir construire l'image).

## Commandes officielles utilisées

```bash
php bin/phpunit
php bin/phpunit --filter TransitionMatrixTest
php bin/phpunit --filter Docs
php bin/phpunit --coverage-clover var/coverage/clover.xml
php bin/console workflow:dump ticket --dump-format=mermaid
bash tests/verifier-tickets.sh
```

Documentation officielle : [les tests Symfony](https://symfony.com/doc/current/testing.html) et [PHPUnit](https://docs.phpunit.de/).

## À retenir

- Une couche de test voit ce que les autres ne voient pas : la matrice les droits, la base l'atomicité, deux processus le verrou, un vrai serveur les sessions.
- Les cas permis s'écrivent en dur, avant le code : 18 sur 288, 270 refusés.
- Un test n'est une preuve qu'après l'avoir vu échouer.
- Les pièges d'un test de course : sans barrière il passe sans course ; la session verrouille ; `curl --parallel` partage ses cookies.
- La documentation se teste comme le code.
