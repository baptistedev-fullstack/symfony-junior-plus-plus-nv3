# 1. La machine à états

## Ce que c'est

Un ticket d'assistance a une vie : il est ouvert, quelqu'un le prend, pose une question, le résout, le demandeur le clôt. Chaque moment est un **état**, et chaque passage d'un état à un autre est une **transition**, qui porte un nom (`take`, `ask`, `resolve`…). Une transition n'est possible que depuis certains états : on ne résout pas un ticket annulé.

Le composant **Workflow** de Symfony décrit ce genre de parcours. Il connaît deux types, qui se distinguent par une seule question : *le sujet peut-il être dans plusieurs états en même temps ?*

| Type | Le sujet est… | Exemple | Dans ce projet |
|---|---|---|---|
| **Machine à états** (`state_machine`) | dans **un seul** état à la fois | un ticket est « En cours » ou « Résolu », jamais les deux | oui |
| **Workflow** (`workflow`) | dans **plusieurs** états à la fois | un article attend à la fois la relecture juridique et la relecture technique | non |

Une machine à états impose donc des règles à la définition : chaque transition a **exactement un état de départ et un état d'arrivée**, et deux transitions qui partent du même état ne peuvent pas porter le même nom. Le composant les contrôle quand le conteneur se construit. Essai fait pour ce guide : donner deux arrivées à `take`, `#[Transition(TicketStatus::New, [TicketStatus::Open, TicketStatus::Cancelled])]`, et lancer `php bin/console lint:container` donne (message écrit dans `AttributeReader.php` du composant Workflow) :

```text
The "take" transition of the state machine defined by "App\Ticket\TicketWorkflow" must have exactly one
input and one output place; repeat the "#[Symfony\Component\Workflow\Attribute\Transition]" attribute
to define several transitions with the same name.
```

Le type n'est écrit nulle part dans [TicketWorkflow.php](../../src/Ticket/TicketWorkflow.php) : `#[AsWorkflow]` prend `WorkflowType::StateMachine` quand on ne dit rien (`vendor/symfony/workflow/Attribute/AsWorkflow.php`, et le CHANGELOG de Workflow 8.2 pour `WorkflowType`). Le service obtenu est bien un `Symfony\Component\Workflow\StateMachine`.

## Pourquoi ça existe

Le même parcours peut s'écrire sans composant, avec un `enum` et un `match`. La conception du niveau a comparé trois approches :

| | Principe | Compromis |
|---|---|---|
| **A, retenue** | Machine à états déclarée dans une classe PHP : `#[AsWorkflow]`, `#[Place]`, `#[Transition]` (nouveau en 8.2) | Peu d'exemples en ligne ; [la fiche 2](02-as-workflow-et-yaml.md) montre aussi l'équivalent YAML |
| B | Configuration YAML classique | Très documentée, mais les noms restent des chaînes loin du code |
| C | `enum` et `match` écrits à la main | Compréhensible, mais ni gardes, ni événements, ni diagramme |

Voici ce que donnerait l'approche C. Ce code **n'est pas dans le dépôt** : c'est l'exemple de ce qu'on aurait écrit.

```php
enum TicketStatus: string
{
    case New = 'new';
    case Open = 'open';
    // …

    public function canGoTo(self $next): bool
    {
        return match ($this) {
            self::New => \in_array($next, [self::Open, self::Cancelled], true),
            self::Open => \in_array($next, [self::Waiting, self::Resolved], true),
            self::Waiting => self::Open === $next,
            self::Resolved => \in_array($next, [self::Open, self::Closed], true),
            self::Closed, self::Cancelled => false,
        };
    }
}
```

Ce `match` répond à une seule question : « ce passage existe-t-il ? ». Dès que le besoin grandit, tout le reste est à écrire soi-même :

| Besoin du projet | Avec `enum` et `match` | Avec `#[AsWorkflow]` |
|---|---|---|
| Savoir si un passage est possible | `canGoTo()`, mais par **état d'arrivée** : `Open` s'atteint par quatre transitions différentes (`take`, `answer`, `resume`, `reopen`), le `match` ne les distingue pas | `can($ticket, 'take')`, par **nom de transition** |
| Dire **pourquoi** c'est refusé | à écrire, avec un type de retour pour la raison | `buildTransitionBlockerList()` : une liste de raisons, que le projet affiche ([fiche 3](03-gardes-et-voters.md)) |
| Afficher seulement les boutons permis | une boucle sur les huit noms, avec les droits | `getEnabledTransitions()` ([TicketController::actions()](../../src/Controller/TicketController.php)) |
| Écrire l'historique et mettre l'email en file au bon moment | appeler ces deux services à la main, après chaque changement, dans chaque endroit qui change l'état | deux écouteurs sur l'événement `completed`, qui ne sont écrits qu'une fois ([fiche 4](04-evenements-et-ecouteurs.md)) |
| Dessiner le parcours | un dessin à la main, qui finit par mentir | `workflow:dump`, contrôlé par un test ([diagramme.md](../diagramme.md)) |
| Refuser un parcours incohérent | rien | le contrôle de la définition, vu plus haut |

Aucune de ces lignes n'est impossible avec l'approche C. Le composant les fournit déjà, avec les mêmes noms partout, et c'est ce qui fait pencher vers A. Le prix de A est réel : un composant de plus à comprendre, et une déclaration par attributs encore récente.

## Où le voir dans ce projet

- [src/Ticket/TicketStatus.php](../../src/Ticket/TicketStatus.php) : les six états, avec leur libellé français dans `#[Place(description: …)]`.
- [src/Ticket/TicketWorkflow.php](../../src/Ticket/TicketWorkflow.php) : le nom (`ticket`), le sujet (`Ticket`), la propriété qui garde l'état (`status`), et les huit transitions.
- [src/Entity/Ticket.php](../../src/Entity/Ticket.php) : la propriété `status`, une énumération que Doctrine range dans une colonne texte (`enumType`).
- [docs/diagramme.md](../diagramme.md) : le dessin, et le tableau des transitions.
- [tests/Ticket/TicketWorkflowTest.php](../../tests/Ticket/TicketWorkflowTest.php), [tests/Ticket/TicketStatusTest.php](../../tests/Ticket/TicketStatusTest.php) et [tests/Ticket/StatusWritersTest.php](../../tests/Ticket/StatusWritersTest.php).

## Comment lire ce code

### Les états : une énumération

```php
enum TicketStatus: string
{
    #[Place(description: 'Nouveau')]
    case New = 'new';

    #[Place(description: 'En cours')]
    case Open = 'open';
    // …
}
```

Les six cas de l'énumération sont les six états : `#[AsWorkflow]` reçoit l'énumération (`places: TicketStatus::class`) et en fait la liste des états. Chaque état doit être un cas et chaque cas un état (c'est écrit dans la documentation de l'attribut, `AsWorkflow::$places`). L'état **initial** du workflow est le **premier cas** de l'énumération, ici `New` : à défaut d'indication, c'est la règle de `AsWorkflow` pour `initialMarking`. Un test le vérifie (`getInitialPlaces()` vaut `['new']`), et c'est le nœud aux bords arrondis du [diagramme](../diagramme.md). Le ticket, lui, commence à `New` parce que sa propriété `status` a cette valeur par défaut.

La description de chaque `#[Place]` est le libellé qu'on affiche : `TicketStatus::label()` la relit par réflexion. Le libellé n'est donc écrit qu'à un seul endroit, à côté du cas qu'il décrit.

### Les transitions : des constantes

```php
#[Transition(TicketStatus::New, TicketStatus::Open)]
public const string TAKE = 'take';
```

La valeur de la constante est le **nom** de la transition (`'take'`) ; l'attribut donne son état de départ et son état d'arrivée. Écrire `TicketWorkflow::TAKE` plutôt que la chaîne `'take'` évite une faute de frappe que PHP ne verrait pas. Les huit constantes sont reprises par le voter, les écouteurs, le contrôleur, les fixtures et les tests.

### Où l'état est rangé

La machine à états lit et écrit l'état dans la propriété `status` du ticket (`markingProperty: 'status'`). Pour cela, elle appelle `getStatus()` et `setStatus()` (`MethodMarkingStore`, dans `vendor/symfony/workflow/MarkingStore/`).

Une conséquence : on aurait voulu rendre l'écriture impossible depuis le reste du code, avec `public private(set) TicketStatus $status` et sans `setStatus()`. **Cela échoue.** Essai fait pour ce guide, avec exactement l'appel que fait le composant :

```text
Error : Cannot modify private(set) property App\Entity\Ticket::$status from scope Symfony\Component\Workflow\MarkingStore\MethodMarkingStore
```

Le composant écrit par `setStatus()` ou par la propriété publique, et ne sait pas appeler une propriété à écriture privée. `setStatus()` reste donc public. Pour que personne d'autre ne s'en serve, [StatusWritersTest](../../tests/Ticket/StatusWritersTest.php) lit les jetons PHP de tout `src/` (hors données de démonstration) et échoue à la première écriture de l'état hors du workflow. Il sait reconnaître huit formes d'appel (`->setStatus(`, `?->`, avec un espace, un retour à la ligne, un commentaire, un appel statique, un appel de première classe, un nom entre guillemets) et en ignore sept qui n'en sont pas (un commentaire, un docblock, du texte, la déclaration de la méthode, `getStatus()`).

### Une transition impossible

```php
$workflow->can($ticket, 'cancel');                     // false si le ticket n'est plus « Nouveau »
$workflow->apply($ticket, 'cancel');                   // lève NotEnabledTransitionException
$workflow->apply($ticket, 'inconnue');                 // lève UndefinedTransitionException
```

Une transition qui n'existe pas lève `UndefinedTransitionException` : c'est une erreur de programmation, le projet ne l'attrape jamais. Une transition qui existe mais n'est pas possible lève `NotEnabledTransitionException`, et `buildTransitionBlockerList()` en donne les raisons. Quand c'est l'**état** qui bloque, la raison porte le code `TransitionBlocker::BLOCKED_BY_MARKING` et un message en anglais ; le projet ne l'affiche jamais et le remplace par une phrase française ([fiche 3](03-gardes-et-voters.md)).

### Deux sorties de l'attente : `answer` et `resume`

**Lu dans le code** (`TicketWorkflow`, `TicketVoter`, `TicketGuard`). Depuis `waiting`, deux transitions mènent à `open` :

| Transition | Qui | Ce qu'elle dit |
|---|---|---|
| `answer` | le demandeur | « voici ma réponse » |
| `resume` | l'agent du ticket, ou un responsable | « je n'ai pas eu de réponse, je reprends le ticket » |

Les deux ont le **même état de départ et le même état d'arrivée** : le diagramme montre deux flèches parallèles, et l'état seul ne dit pas laquelle a servi. C'est pourquoi chaque ligne d'historique et chaque email portent le **nom de l'action** (« Réponse du demandeur », « Reprise sans réponse »), écrit dans `TicketWorkflow::LABELS`. Sans lui, un lecteur de l'historique ne saurait pas si le demandeur a répondu.

`resume` demande un commentaire (la raison de la reprise), prévient le demandeur, et **ne change pas l'agent** : un responsable qui reprend n'est pas inscrit comme agent du ticket. Comme `take`, `ask` et `resolve`, personne ne reprend son propre ticket, responsable compris. Le bouton s'appelle « Reprendre sans réponse ». « Répondre » et « Reprendre sans réponse » ne sont jamais proposés à la même personne : le premier est celui du demandeur, le second celui de l'agent ou d'un responsable qui n'est pas le demandeur (un test passe en revue sept profils, dont un responsable ou un agent qui a lui-même ouvert le ticket).

Une fois le ticket « En cours », « Résoudre » redevient possible : un ticket abandonné par son demandeur se résout donc en deux actions (reprendre, puis résoudre), et l'historique garde la raison de la reprise. Une seule transition suffisait, au prix de ce deuxième clic. Ce niveau n'a ni délai, ni relance automatique : rien ne reprend un ticket tout seul.

## À essayer

1. Affichez le diagramme : `php bin/console workflow:dump ticket --dump-format=mermaid` (avec Docker, ajoutez `docker compose exec app` devant). Comparez-le à [docs/diagramme.md](../diagramme.md).
2. Regardez le service : `php bin/console debug:container state_machine.ticket --env=prod --no-debug` (avec une variable `APP_SECRET` quelconque). La classe est `Symfony\Component\Workflow\StateMachine`. En mode debug, `debug.state_machine.ticket` (un `TraceableWorkflow`) l'enveloppe pour le profileur.
3. Dans `TicketWorkflow`, donnez deux arrivées à `take` comme ci-dessus, puis `php bin/console lint:container` : l'erreur citée plus haut. Remettez la ligne (`git checkout src/Ticket/TicketWorkflow.php`).
4. Lancez `php bin/phpunit --filter StatusWritersTest`, puis ajoutez dans l'action `show()` de `TicketController` la ligne `$ticket->setStatus(TicketStatus::Closed);` : le test échoue et donne `Controller/TicketController.php:91` (le fichier et la ligne). Retirez-la.

## Commandes officielles utilisées

```bash
php bin/console workflow:dump ticket --dump-format=mermaid
php bin/console debug:container state_machine.ticket --env=prod --no-debug
php bin/console lint:container
```

Documentation officielle : [le composant Workflow](https://symfony.com/doc/current/workflow.html) et [les machines à états](https://symfony.com/doc/current/workflow/workflow-and-state-machine.html).

## À retenir

- Un ticket est dans **un seul** état à la fois : c'est une machine à états, le type par défaut de `#[AsWorkflow]`.
- Les états sont les cas d'une énumération ; les transitions sont des constantes, nommées, avec un état de départ et un état d'arrivée.
- Un `enum` et un `match` disent si un passage existe. Ni les raisons d'un refus, ni les événements, ni le diagramme ne viennent avec : le composant les fournit.
- Une transition inconnue est une erreur de code ; une transition impossible est un cas normal, dont on affiche la raison.
- L'état reste modifiable par `setStatus()` : un test l'interdit ailleurs que dans le workflow.
