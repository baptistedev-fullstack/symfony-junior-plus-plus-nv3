# 4. Les événements et les écouteurs

## Ce que c'est

Quand on applique une transition, le composant Workflow ne se contente pas de changer l'état : il **annonce** ce qu'il fait, étape par étape, par des événements. Une classe qui veut réagir (écrire une ligne d'historique, mettre un email en file, désigner l'agent) s'abonne à l'étape qui l'intéresse : c'est un **écouteur**. Le bureau des tickets ne connaît aucun de ces écouteurs : il applique la transition, et ils se déclenchent.

## Pourquoi ça existe

Sans événements, chaque endroit qui change l'état d'un ticket devrait penser à écrire l'historique, puis à prévenir la bonne personne, dans le bon ordre. Le jour où l'on oublie l'un des deux, on a un ticket qui a changé sans que personne le sache. Avec des événements, la règle « chaque changement d'état s'écrit dans l'historique » est écrite **une fois**, à côté de la classe qui l'applique, et vaut pour tous les chemins qui mènent à `apply()`.

## Où le voir dans ce projet

| Écouteur | Événement | Rôle |
|---|---|---|
| [TicketGuard](../../src/Ticket/TicketGuard.php) | `guard` (toutes les transitions) | bloquer, avec une raison ([fiche 3](03-gardes-et-voters.md)) |
| [TicketAssignment](../../src/Ticket/TicketAssignment.php) | `transition`, pour `take` seulement | faire de la personne qui prend le ticket son agent |
| [TicketHistory](../../src/Ticket/TicketHistory.php) | `completed` | écrire la ligne d'historique ([fiche 6](06-journal-d-audit.md)) |
| [TicketNotifier](../../src/Ticket/TicketNotifier.php) | `completed`, **après** `TicketHistory` | mettre les emails en file, un par destinataire ([fiche 7](07-notifications.md)) |

Et [src/Ticket/TicketWorkflow.php](../../src/Ticket/TicketWorkflow.php) pour `eventsToDispatch`, [tests/Ticket/ListenerOrderTest.php](../../tests/Ticket/ListenerOrderTest.php) pour l'ordre.

## Comment lire ce code

### L'ordre des événements

`Workflow::apply()` suit toujours le même fil (lisible dans `vendor/symfony/workflow/Workflow.php`) :

| # | Étape | Événement | Ce que l'état vaut à cet instant |
|---|---|---|---|
| 1 | contrôle | `guard` | l'ancien état. Peut **bloquer** |
| 2 | départ de l'ancien état | `leave` | l'ancien état |
| 3 | la transition | `transition` | l'ancien état |
| 4 | arrivée dans le nouvel état | `enter` | l'ancien état |
| 5 | **écriture de l'état** dans le ticket | (aucun) | **le nouvel état** |
| 6 | | `entered` | le nouvel état |
| 7 | | `completed` | le nouvel état |
| 8 | | `announce` | le nouvel état ; **désactivé ici** |

Chaque étape est diffusée sous trois noms, du plus général au plus précis : `workflow.completed`, `workflow.ticket.completed`, `workflow.ticket.completed.take`. Un écouteur choisit son niveau : `#[AsCompletedListener(workflow: 'ticket')]` écoute les changements de tout le workflow ; `#[AsTransitionListener(workflow: 'ticket', transition: TicketWorkflow::TAKE)]` écoute seulement `take`.

Où mettre chaque réaction découle de ce tableau :

- **`TicketAssignment` écoute `transition`** : elle change l'agent du ticket, une donnée qui ne dépend pas du nouvel état. Elle est dans la même transaction que le reste.
- **`TicketHistory` écoute `completed`** : elle a besoin du **nouvel** état (`$ticket->getStatus()`), qui n'est écrit qu'à l'étape 5. Elle lit l'**ancien** dans la transition elle-même (`$transition->getFroms()[0]`).
- **`TicketNotifier` écoute `completed`** aussi : on n'annonce un changement que quand il est fait.

Aucun de ces événements n'est une promesse que la transaction ira jusqu'au bout. Les écouteurs travaillent **dans la transaction** que le bureau des tickets a ouverte ([fiche 5](05-transaction-et-verrou.md)) : si l'un d'eux échoue, rien n'est enregistré, ni l'historique, ni l'email en file, ni l'état. C'est la raison de ne pas envoyer l'email dans l'écouteur : on met un **message en file**, qui n'existe que si la transaction réussit.

### `before` et `after`

Deux écouteurs de même événement et de même priorité passent dans l'ordre de leur enregistrement, un ordre qu'on ne déclare nulle part. `TicketNotifier` **a besoin** que `TicketHistory` ait déjà écrit sa ligne (chaque message d'email porte l'identifiant de la ligne), alors il le dit :

```php
#[AsCompletedListener(workflow: 'ticket', after: TicketHistory::class)]
final readonly class TicketNotifier
```

`before` et `after` sont nouveaux en 8.2 (CHANGELOG de Workflow et de EventDispatcher) et prennent un service, une classe ou `service::méthode`. Quand on les utilise, la priorité reste `null` : l'attribut n'en pose plus de valeur par défaut. Le conteneur trie les écouteurs à la compilation (`RegisterListenersPass`).

Un test de ce niveau a montré pourquoi la déclaration compte. Dans [ListenerOrderTest](../../tests/Ticket/ListenerOrderTest.php), on retire `after: TicketHistory::class` : le test de l'ordre réel (`testHistoryIsWrittenBeforeTheNotification`) **continue de passer**, parce que `TicketHistory` est enregistré avant `TicketNotifier` (même priorité, ordre d'enregistrement). Seul le second test, qui lit la déclaration par réflexion (`testTheNotifierDeclaresThatItComesAfterTheHistory`), échoue. Un test d'ordre qui ne regarde que le résultat peut donc réussir par chance.

Et si l'ordre était faux malgré tout ? `TicketHistory::pull()` lève une `LogicException` explicite (« TicketNotifier doit passer après TicketHistory »), plutôt que de laisser le notifieur envoyer le message d'un autre changement. Le `WeakMap` qui garde la ligne est expliqué dans [la fiche 6](06-journal-d-audit.md).

### Désactiver announce

```php
eventsToDispatch: ['!workflow.announce']
```

Sans cette ligne, **tous** les événements sont diffusés. Avec elle : tous **sauf** `announce`. Le `!` (nouveau en 8.2, CHANGELOG de Workflow) retourne la liste : on nomme ce qu'on **refuse**, et un événement ajouté plus tard par Symfony sera diffusé par défaut. Mélanger une entrée avec `!` et une sans lève une `InvalidArgumentException`, et `workflow.guard` ne peut pas être désactivé (`Workflow::__construct()`).

Pourquoi couper `announce` : cet événement recalcule, à la fin de **chaque** transition, quelles transitions sont possibles (`Workflow::announce()` appelle `getEnabledTransitions()`), et donc rejoue **les gardes** pour toutes les transitions qui partent du nouvel état. Mesuré pour ce guide avec un compteur d'appels sur l'écouteur de garde, pour un `take` qui réussit (de `new` vers `open`) :

| `eventsToDispatch` | Appels de la garde |
|---|---|
| tous les événements | 4 : `take`, `take`, `ask`, `resolve` |
| `['!workflow.announce']` | 2 : `take`, `take` |

Les deux appels de `take` sont voulus : l'un vient de `buildTransitionBlockerList()` dans `TicketDesk` (pour avoir la raison du refus), l'autre de `apply()` qui revérifie. Les deux appels en plus (`ask`, `resolve`) sont les transitions qui partent de `open` : leurs gardes sont évaluées pour **personne**, puisqu'aucun écouteur de ce projet n'écoute `announce`. Chaque appel consulte le voter. Rien n'est cassé en le laissant ; on évite seulement du travail inutile.

### Le répartiteur compilé

Les écouteurs ne sont pas ajoutés à l'exécution : Symfony 8.2 les décrit **à la compilation du conteneur**. Le répartiteur d'événements de l'application est un `CompiledEventDispatcher` (CHANGELOG de EventDispatcher 8.2) : sa liste d'écouteurs, déjà triée, est une constante du conteneur compilé, et un écouteur n'est instancié que quand son événement arrive. On le vérifie dans le conteneur de production (`var/cache/prod`, classe `App_KernelProdContainer`). En mode debug (les tests, le serveur de développement), un `TraceableEventDispatcher` l'enveloppe pour le profileur.

Deux conséquences pour qui écrit un écouteur :

1. **Un écouteur se déclare, il ne s'ajoute pas.** Appeler `$dispatcher->addListener()` sur un `CompiledEventDispatcher` est **déprécié** en 8.2 (le message : « declare the listener in the container or add it to a "ScopedEventDispatcher" wrapping this one instead »). Ce projet ne le fait nulle part : tous ses écouteurs sont des attributs.
2. **Un écouteur à durée de vie limitée va dans un `ScopedEventDispatcher`.** Cette classe ajoute des écouteurs à ceux d'un autre répartiteur **sans le modifier** (CHANGELOG 8.2). Le projet ne l'instancie pas lui-même, mais il s'en sert sans le savoir : `messenger:consume` (donc le worker de [la fiche 7](07-notifications.md)) y met les écouteurs de ses options (`--limit`, `--failure-limit`, `--memory-limit`, et la remise à zéro des services entre deux messages) : CHANGELOG de Messenger 8.2 et `ConsumeMessagesCommand`.

## À essayer

1. Affichez qui écoute quoi : `php bin/console debug:event-dispatcher workflow.ticket.completed` (deux lignes, `TicketHistory` puis `TicketNotifier`), puis `php bin/console debug:event-dispatcher workflow.ticket.transition.take`.
2. Retirez `after: TicketHistory::class` de `TicketNotifier` et lancez `php bin/phpunit --filter ListenerOrderTest` : un seul test échoue, celui de la déclaration. Remettez-le (`git checkout src/Ticket/TicketNotifier.php`).
3. Dans `TicketWorkflow`, écrivez `eventsToDispatch: ['!workflow.announce', 'workflow.entered']` puis `php bin/console lint:container` : le conteneur refuse de se construire (message « Cannot mix allow-list and block-list entries in "events_to_dispatch" », écrit dans `WorkflowBundle.php`, relayé par `WorkflowAttributePass`). Remettez la ligne d'origine.

## Commandes officielles utilisées

```bash
php bin/console debug:event-dispatcher workflow.ticket.completed
php bin/console debug:event-dispatcher workflow.ticket.transition.take
php bin/phpunit --filter ListenerOrderTest
php bin/console lint:container
```

Documentation officielle : [les événements du Workflow](https://symfony.com/doc/current/workflow.html#using-events) et [le composant EventDispatcher](https://symfony.com/doc/current/components/event_dispatcher.html).

## À retenir

- Un `apply()` diffuse `guard`, `leave`, `transition`, `enter`, puis écrit l'état, puis `entered`, `completed`, `announce`. Ce qui a besoin du **nouvel** état écoute `completed`.
- Les écouteurs travaillent dans la transaction du changement : s'il échoue, aucun n'a laissé de trace.
- `before` et `after` disent l'ordre voulu. Un test qui ne regarde que le résultat peut réussir par chance ; il faut aussi lire la déclaration.
- `!workflow.announce` coupe un événement dont personne ne se sert et dont le coût est des gardes rejouées pour rien.
- Un écouteur se déclare dans le conteneur ; `addListener()` sur le répartiteur compilé est déprécié en 8.2.
