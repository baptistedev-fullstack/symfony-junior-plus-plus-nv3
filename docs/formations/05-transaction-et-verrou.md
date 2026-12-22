# 5. La transaction et le verrou

## Ce que c'est

Une transition change plusieurs choses à la fois : l'état du ticket, l'agent quand on prend le ticket, une ligne d'historique, un ou deux messages d'email en file (un par destinataire). Ces écritures doivent réussir **ensemble** ou ne pas exister : c'est une **transaction**.

Mais une transaction ne suffit pas quand deux personnes agissent au même instant. Deux agents ouvrent le même ticket « Nouveau », cliquent sur « Prendre » dans la même seconde : chacun lit « Nouveau », chacun écrit « En cours ». Le **verrou** règle cela : le second attend la fin du premier, relit, et découvre que le ticket n'est plus « Nouveau ».

## Pourquoi ça existe

Le composant Workflow vérifie l'état **en mémoire**, sur l'objet qu'on lui donne. Si cet objet a été lu avant que l'autre agent ne valide, il est périmé, et le composant l'accepte : pour lui, rien ne s'oppose à `take`. Aucune erreur, aucun message : les deux agents croient avoir pris le ticket, le dernier écrit par-dessus le premier, l'historique a deux lignes `take`, et deux emails partent.

## Où le voir dans ce projet

- [src/Ticket/TicketDesk.php](../../src/Ticket/TicketDesk.php) : `apply()` (la transaction, le verrou, l'ordre des contrôles).
- [src/Controller/TicketController.php](../../src/Controller/TicketController.php) : `transition()` (ce qui se passe après un refus).
- [tests/Ticket/TicketDeskConcurrencyTest.php](../../tests/Ticket/TicketDeskConcurrencyTest.php) et [tests/Ticket/apply-in-process.php](../../tests/Ticket/apply-in-process.php) : deux vrais processus.
- [tests/Ticket/TicketDeskTest.php](../../tests/Ticket/TicketDeskTest.php) : l'annulation de tout en cas de panne, le refus qui ferme l'EntityManager.
- [tests/verifier-tickets.sh](../../tests/verifier-tickets.sh) : la même course, par le site de production.

## Comment lire ce code

```php
$this->entityManager->wrapInTransaction(function () use (…): void {
    $this->entityManager->refresh($ticket, LockMode::PESSIMISTIC_WRITE);

    $this->checkTheStateAndTheRights($ticket, $transition);
    $this->checkTheComment($transition, $comment, $validEncoding);

    $this->workflow->apply($ticket, $transition, ['comment' => $comment]);
});
```

### La transaction

`wrapInTransaction()` ouvre la transaction, exécute la fonction, fait le `flush()` puis le `commit()`. Si la fonction **lève une exception**, tout est annulé (`rollBack()`). Les écouteurs ([fiche 4](04-evenements-et-ecouteurs.md)) s'exécutent dans `workflow->apply()`, donc dans la même transaction : l'historique, l'agent et le message en file sont écrits au `flush()` final, ou pas du tout. Deux tests le prouvent en faisant échouer la fin du parcours par une panne simulée (`FailureSwitch`) :

- `testAFailureAfterTheChangeRollsEverythingBack` : l'état revient à `new`, l'agent est vide, 0 ligne d'historique, 0 message en file ;
- `testAFailureWhileQueueingRollsEverythingBack` : même résultat quand c'est la mise en file qui échoue ;
- `testAFailureDuringAClosureRemovesBothMessages` : un responsable clôt, ce qui met deux messages en file (le demandeur, l'agent). Que la panne survienne à la mise en file du second ou après le changement, **les deux messages disparaissent** avec l'historique : 0 message en file.

### Le verrou

`refresh($ticket, LockMode::PESSIMISTIC_WRITE)` fait deux choses : il **relit** la ligne (l'objet en mémoire reprend l'état de la base) et il la **verrouille** (`SELECT … FOR UPDATE`). Le second agent qui arrive à cette ligne **attend** que le premier ait validé ou annulé. Quand il obtient enfin le verrou, PostgreSQL (niveau d'isolation par défaut `read committed`, vérifié avec `SHOW default_transaction_isolation`) lui rend la version **validée** par le premier : l'état est `open`. Le composant refuse alors `take`, et `TicketDesk` donne le message « Ce ticket est « En cours » : cette action n'est plus possible. ».

Le verrou n'existe que **dans** une transaction, et la fin de la transaction le libère : c'est pourquoi `refresh()` est à l'intérieur de `wrapInTransaction()`.

### La course, montrée puis réglée

Le test `TicketDeskConcurrencyTest` lance **deux vrais processus PHP** (`apply-in-process.php`, chacun avec son noyau et sa connexion à la base) qui prennent le même ticket. Pour que la course ait vraiment lieu, le test les synchronise :

1. chaque processus charge le ticket (« Nouveau ») et écrit `READY` ;
2. quand les deux sont prêts, le test crée le fichier `go` ;
3. le test ne laisse valider que lorsque la course a **réellement eu lieu** : soit les deux transactions sont ouvertes en même temps (sans verrou), soit un processus attend le verrou de l'autre (la base le dit : `pg_blocking_pids`). Sinon il **échoue** au lieu de passer sans rien prouver.

Mesuré dans ce projet, en remplaçant `refresh($ticket, LockMode::PESSIMISTIC_WRITE)` par `refresh($ticket)` :

| | Résultat sur 10 lancements du test |
|---|---|
| sans verrou | 10 échecs : `{"un":{"result":"ok"},"deux":{"result":"ok"}}` (les deux « ont pris » le ticket) |
| avec verrou | 10 réussites : un `ok`, un `refused`, une seule ligne d'historique, un seul message |

Le script `tests/verifier-tickets.sh`, qui joue la même course sur le site de production (dix requêtes simultanées, cinq de chaque agent, par dix sessions), donne sans verrou 6 échecs sur 6 en trois tentatives, et avec verrou 10 réussites sur 10. Sans verrou, avec **une seule** tentative, il a échoué 8 fois sur 10 : deux lancements ont donc donné un résultat correct sans verrou. Une course est une probabilité, pas une certitude : c'est la raison de la barrière du test, et celle des trois tentatives du script.

Ce que ce test ne prouve **pas** : il ouvre lui-même la transaction autour du bureau. Il passerait donc aussi sans celle de `TicketDesk`, qui est vérifiée par `TicketDeskTest`. Le commentaire en tête de `apply-in-process.php` le dit.

### L'ordre des contrôles

À l'intérieur de la transaction, **après** le verrou, `TicketDesk` contrôle dans l'ordre : l'état, le droit, le commentaire ([fiche 3](03-gardes-et-voters.md)). Le verrou vient en premier parce que l'état n'a de sens qu'une fois relu.

La longueur du commentaire est comptée en **caractères** : `COMMENT_MAX_LENGTH` vaut 2 000, et « é » en compte un, pas deux (`mb_strlen`). Un formulaire envoie `\r\n` pour un retour à la ligne : le navigateur en compte un, le serveur en verrait deux, donc `clean()` les remplace par `\n` avant de compter.

### Un refus ferme l'EntityManager

Un refus est une exception levée **dans** `wrapInTransaction()`. Doctrine en tire la conséquence : **il ferme l'EntityManager** (`close()`, appelé avant l'annulation de la transaction dans le `finally`), pour ne pas laisser travailler un gestionnaire dont l'état en mémoire n'est plus sûr. Mesuré avec une panne simulée après le changement :

- l'exception est levée, et l'EntityManager est fermé (`isOpen()` vaut `false`) ;
- l'objet `Ticket` en mémoire dit `open`, alors que la base dit `new` : l'objet n'est plus celui de la base ;
- 0 ligne d'historique, 0 message en file ;
- un `flush()` de plus lève `Doctrine\ORM\Exception\EntityManagerClosed` (« The EntityManager is closed. »).

Un refus décidé **avant** `workflow->apply()` (mauvais état, droit, commentaire) ferme lui aussi l'EntityManager, mais l'objet y est resté **tel que la base l'avait relu** par `refresh()`. Seul un échec après `apply()` laisse un objet en désaccord avec la base.

Le contrôleur en tire la règle : après `TransitionRefused`, il **redirige tout de suite** (code 303), sans rien relire ni afficher dans cette requête. La page suivante est une nouvelle requête, donc un nouvel EntityManager :

```php
try {
    $desk->apply($ticket, $transition, \is_string($comment) ? $comment : null);
} catch (TransitionRefused $refused) {
    $this->addFlash('error', $refused->getMessage());

    return $this->back($ticket);
}
```

Dans un processus qui sert plusieurs requêtes (FrankenPHP, un worker), Symfony remet les services à zéro entre deux requêtes, dont l'EntityManager (déduit du fonctionnement du noyau, non mesuré ici ; le script de production joue pourtant un refus suivi d'une requête réussie sur le même processus) ; `testTheDeskWorksAgainOnceTheEntityManagerIsReset` simule ce que fait le noyau (`resetManager()`) et vérifie qu'un nouveau changement marche ensuite.

### Le commentaire tapé et un refus

La zone de texte du commentaire n'a **pas** d'attribut `required` : l'obligation dépend du bouton cliqué (« Prendre » n'en veut pas, « Résoudre » en exige un), et un seul champ sert tous les boutons. Seul `maxlength` (2 000) agit dans le navigateur. La vérification qui compte est donc celle du serveur.

Comme le contrôleur redirige après un refus, **le texte tapé n'est pas remis dans la zone** de la page suivante. En usage normal il n'est perdu que si le ticket a changé entre-temps (la page était périmée) ou si le serveur refuse le texte (caractères que PostgreSQL ne sait pas stocker, UTF-8 invalide). Un jeton CSRF expiré a le même effet. Le texte est alors à retaper : c'est une limite connue, que le projet ne cherche pas à cacher.

### Le double clic à l'ouverture

Ce verrou protège les **changements d'état** d'un ticket qui existe. Il ne protège pas l'**ouverture** : le formulaire « Nouvelle demande » crée un ticket à chaque envoi. Un double clic sur « Envoyer » peut donc créer **deux tickets** : rien dans le projet ne les reconnaît comme le même. Le correctif (un jeton à usage unique dans le formulaire) est volontairement laissé hors de ce niveau.

## À essayer

1. Lancez `php bin/phpunit --filter TicketDeskConcurrencyTest` : réussite, avec deux vrais processus.
2. Dans `TicketDesk::apply()`, remplacez `LockMode::PESSIMISTIC_WRITE` par `LockMode::NONE` et relancez : le test échoue avec les deux résultats `ok`. Remettez le verrou (`git checkout src/Ticket/TicketDesk.php`).
3. Lancez `php bin/phpunit --filter 'TicketDeskTest::testAFailureAfterTheChangeRollsEverythingBack'` : l'état et l'historique sont revenus en arrière.
4. Sur le site, ouvrez le même ticket « Nouveau » dans deux navigateurs, connectés comme `chloe@example.com` et `david@example.com`, cliquez « Prendre » dans le premier puis dans le second : le second lit « Ce ticket est « En cours » : cette action n'est plus possible. ».

## Commandes officielles utilisées

```bash
php bin/phpunit --filter TicketDeskConcurrencyTest
php bin/phpunit --filter TicketDeskTest
tests/verifier-tickets.sh
```

Documentation officielle : [les transactions Doctrine](https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/transactions-and-concurrency.html) (dont le verrou pessimiste).

## À retenir

- Toutes les écritures (état, agent, historique, messages en file), une transaction : tout ou rien.
- Le composant Workflow lit l'état en mémoire : sans relecture verrouillée, deux agents peuvent « prendre » le même ticket.
- `refresh()` avec `PESSIMISTIC_WRITE` relit **et** verrouille : le second attend, puis lit la vérité.
- Un échec dans `wrapInTransaction()` ferme l'EntityManager : on redirige tout de suite.
- Le commentaire tapé est perdu après un refus ; le verrou ne protège pas l'ouverture d'un ticket (double clic).
