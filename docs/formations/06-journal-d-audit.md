# 6. Le journal d'audit

## Ce que c'est

Chaque changement d'état d'un ticket laisse une **ligne d'historique** : qui a fait quoi, quand, de quel état à quel état, avec quel commentaire. Les lignes ne se corrigent pas et ne se suppriment pas depuis l'application : on ajoute, jamais on ne récrit. C'est ce qu'on appelle un journal d'audit (en anglais, *audit trail*).

Il ne faut pas le confondre avec l'option `auditTrail` du composant Workflow (`#[AsWorkflow(auditTrail: true)]`, désactivée par défaut) : celle-là écrit les transitions **dans les journaux techniques** (les logs). Ici l'historique est une donnée du produit, que la page du ticket affiche : il est dans la base.

## Pourquoi ça existe

Un ticket d'assistance est une discussion : « pourquoi est-il revenu à En cours ? », « qui l'a résolu ? ». L'état seul ne le dit pas, il ne garde que le dernier mot. Avec l'historique, la personne qui lit le ticket reconstitue ce qui s'est passé, et le responsable sait qui a décidé quoi.

## Où le voir dans ce projet

- [src/Entity/TicketEvent.php](../../src/Entity/TicketEvent.php) : une ligne.
- [src/Ticket/TicketHistory.php](../../src/Ticket/TicketHistory.php) : l'écouteur qui l'écrit.
- [src/Ticket/TicketActor.php](../../src/Ticket/TicketActor.php) : le membre qui agit.
- [src/Repository/TicketEventRepository.php](../../src/Repository/TicketEventRepository.php) : `findHistory()`.
- [templates/ticket/show.html.twig](../../templates/ticket/show.html.twig) : la liste « Historique ».
- [docs/base-de-donnees.md](../base-de-donnees.md) : la table `ticket_event`.
- [tests/Controller/TicketPageTest.php](../../tests/Controller/TicketPageTest.php) et [tests/Ticket/TicketDeskTest.php](../../tests/Ticket/TicketDeskTest.php).

## Comment lire ce code

### Ce qui est écrit

| Colonne | Contenu |
|---|---|
| `id` | un UUID version 7, créé **dans le constructeur** |
| `ticket_id` | le ticket concerné |
| `actor_id` | le membre qui a agi |
| `transition` | le nom : `take`, `ask`, `resume`… |
| `from_status`, `to_status` | l'état avant et l'état après |
| `comment` | le commentaire, ou `NULL` |
| `occurred_at` | l'heure, en UTC, sans fuseau |

Tous les attributs de `TicketEvent` sont `readonly` et la classe n'a **aucun modificateur** : une ligne ne se change pas en PHP. Le dépôt n'a aucune méthode qui en supprime.

Trois détails de la classe :

- **L'identifiant existe avant l'enregistrement.** Un UUID se génère sans la base ; un numéro automatique n'existerait qu'après le `flush()`. Or chaque message d'email porte l'identifiant de la ligne ([fiche 7](07-notifications.md)), et il est mis en file **avant** ce `flush()`.
- **UUID v7.** Il croît avec le temps : deux lignes de la même seconde se départagent par leur identifiant (`findHistory()` trie par `occurredAt`, puis par `id`).
- **L'heure est convertie en UTC.** Doctrine range un `datetime_immutable` sans fuseau : on convertit une fois, et la page l'affiche à l'heure de Paris (`testDatesInSummerAreShownAtParisTimeUtcPlusTwo`).

### Qui écrit la ligne : `TicketHistory`

```php
#[AsCompletedListener(workflow: 'ticket')]
final class TicketHistory
{
    public function __invoke(CompletedEvent $event): void
    {
        // … construit la ligne : acteur, transition, ancien état, nouvel état, commentaire, heure
        $this->entityManager->persist($line);
        $this->written[$ticket] = $line;
    }
}
```

La ligne se fait sur `completed` ([fiche 4](04-evenements-et-ecouteurs.md)) : à ce moment-là le nouvel état est écrit. L'ancien état vient de la transition (`getFroms()[0]`), le commentaire du contexte de `apply()` (`$event->getContext()['comment']`), l'heure d'une `ClockInterface` (donc d'une horloge qu'un test peut figer).

### L'acteur : `TicketActor`

La ligne garde le **membre qui agit**, pas celui de la session : la session peut contenir une copie du membre que l'EntityManager ne connaît plus (le commentaire de `TicketActor` le dit). `TicketActor::member()` demande donc à Doctrine une référence au membre par son identifiant (`getReference()`), un objet que l'EntityManager connaît.

### Le `WeakMap` : passer la ligne au notifieur

`TicketNotifier` a besoin de la ligne que `TicketHistory` vient d'écrire. Elle est gardée, le temps du changement, dans un **`WeakMap`** indexé par le ticket, puis reprise **une seule fois** (`pull()`), qui l'oublie.

Pourquoi pas une simple propriété `$lastLine` ? Les services d'une application servie par un worker ou par FrankenPHP **survivent** d'une requête à l'autre. Une propriété garderait la ligne du changement précédent, et un notifieur qui passerait avant l'historique enverrait le message d'un autre changement, sans erreur. Avec le `WeakMap`, la ligne est liée au ticket et disparaît avec lui ; avec `pull()`, elle ne sert qu'une fois ; et un ordre faux lève une `LogicException` ([fiche 4](04-evenements-et-ecouteurs.md)).

### Pourquoi dans la même transaction

`TicketHistory` travaille dans la transaction du changement d'état ([fiche 5](05-transaction-et-verrou.md)) : la ligne est écrite au `flush()` final, avec le nouvel état. Les deux réussissent ou échouent **ensemble**. Sans cela, on pourrait avoir un ticket « Résolu » sans la ligne qui dit par qui, ou une ligne qui annonce un changement qui n'a pas eu lieu : un journal qui ment est pire qu'un journal absent. Deux tests le montrent (une panne simulée après le changement, une panne pendant la mise en file) : l'état, l'agent, l'historique et la file reviennent tous en arrière, et un refus n'écrit rien (`testARefusalWritesNothing`).

### Ce qu'on voit sur la page

```twig
{{ ui.datetime(event.occurredAt) }} par <strong>{{ event.actor.displayName }}</strong>
: {{ event.transitionLabel }} (de « {{ event.fromStatus.label }} » à « {{ event.toStatus.label }} »)
```

Le nom de l'action vient de `TicketWorkflow::LABELS`, par `TicketEvent::getTransitionLabel()`. Il est nécessaire : `answer` et `resume` partent du même état (« En attente ») et arrivent au même (« En cours »), et seule l'action dit si le demandeur a répondu ou si l'agent a repris sans réponse (`testTheHistoryTellsAnAnswerFromAResumeWithoutAnAnswer`).

Le commentaire est affiché avec `|nl2br` : Twig **échappe d'abord**, puis convertit les retours à la ligne. Un commentaire `<script>alert('x')</script>` s'affiche tel quel, comme du texte (`testHistoryIsEscapedKeepsLineBreaksAndShowsAZero`). Ce même test vérifie que le commentaire `0` s'affiche (c'est un vrai commentaire, pas une absence) et qu'une ligne sans commentaire n'affiche pas de bloc vide.

### La limite du journal

L'historique est **protégé par l'application**, pas par la base. La table `ticket_event` n'a ni règle ni déclencheur qui refuse un `UPDATE` ou un `DELETE`, et l'utilisateur de l'application (`app`, créé par `POSTGRES_USER` dans `compose.yaml`) a tous les droits dessus. Une personne qui administre la base peut donc **modifier ou effacer** l'historique, sans que rien ne le signale. Ce niveau ne le traite pas : un journal opposable demanderait un utilisateur de base qui ne peut qu'insérer, ou un journal écrit ailleurs, ou une chaîne de contrôle.

## À essayer

1. Prenez un ticket « Nouveau » comme `chloe@example.com` : une ligne apparaît dans « Historique », avec l'heure de Paris.
2. Comptez les lignes : `docker compose exec database psql -U app -d app -c "SELECT count(*) FROM ticket_event"` (20 après le chargement des fixtures).
3. Lancez `php bin/phpunit --filter 'TicketDeskTest::testAFailureAfterTheChangeRollsEverythingBack'` : aucun reste.
4. Cherchez qui crée des lignes : `grep -rn "new TicketEvent" src` ne trouve que `TicketHistory` (le vrai parcours) et `AppFixtures` (les données de démonstration).

## Commandes officielles utilisées

```bash
php bin/console doctrine:migrations:migrate --no-interaction
php bin/phpunit --filter TicketPageTest
```

Documentation officielle : [Doctrine et Symfony](https://symfony.com/doc/current/doctrine.html), [le composant Uid](https://symfony.com/doc/current/components/uid.html), [le composant Clock](https://symfony.com/doc/current/components/clock.html).

## À retenir

- Une ligne par changement d'état : qui, quoi, quand, de quel état à quel état, avec quel commentaire.
- Écrite dans **la même transaction** que le changement : les deux existent, ou aucun.
- L'identifiant est créé avant l'enregistrement (UUID v7) ; la ligne passe au notifieur par un `WeakMap`, pas par une propriété.
- L'application n'écrit qu'à la fin et ne corrige jamais ; la base, elle, ne l'interdit pas : un administrateur de la base peut modifier l'historique.
