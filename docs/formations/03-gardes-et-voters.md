# 3. Les gardes et les voters

## Ce que c'est

Une transition n'est pas toujours permise, même quand l'état s'y prête. Un ticket « En cours » peut être résolu, mais pas par n'importe qui, et pas par la personne qui l'a ouvert. Le composant Workflow appelle cela une **garde** : un contrôle qui s'exécute chaque fois qu'on demande si une transition est possible, et qui peut la **bloquer** en donnant une raison.

Ce projet distingue quatre contrôles, et chacun a sa place :

| Contrôle | Question | Où il est écrit |
|---|---|---|
| **L'état** | Le passage existe-t-il depuis l'état actuel ? | Le workflow lui-même ([fiche 1](01-machine-a-etats.md)) |
| **Le droit** | Cette personne a-t-elle le droit de faire cette action sur ce ticket ? | [TicketVoter](../../src/Security/Voter/TicketVoter.php) |
| **La règle métier** | Personne ne prend, ne questionne, ne reprend ni ne résout son propre ticket | [TicketGuard](../../src/Ticket/TicketGuard.php) |
| **Le commentaire** | L'action exige-t-elle un commentaire, et est-il acceptable ? | [TicketDesk](../../src/Ticket/TicketDesk.php), pas dans une garde : voir plus bas |

## Pourquoi ça existe

Un droit répond à « qui ? » et dépend du rôle et du lien avec le ticket : c'est ce que fait un **voter** dans Symfony, que l'on interroge avec `isGranted()`. Une règle métier répond à « dans quelle situation ? » : le droit d'un responsable de résoudre un ticket ne dit pas qu'il peut résoudre **le sien**. Mélanger les deux dans une seule méthode donne des `if` imbriqués qu'on n'ose plus toucher. Les séparer donne deux endroits courts, testables ensemble par [la matrice](08-tester-un-processus.md).

## Où le voir dans ce projet

- [src/Security/Voter/TicketVoter.php](../../src/Security/Voter/TicketVoter.php) : un attribut par transition (`ticket.take`, `ticket.ask`…), et la raison de chaque refus.
- [src/Ticket/TicketGuard.php](../../src/Ticket/TicketGuard.php) : l'écouteur de garde de tout le workflow.
- [src/Entity/Member.php](../../src/Entity/Member.php) : `is()`, qui compare deux membres.
- [src/Ticket/TicketDesk.php](../../src/Ticket/TicketDesk.php) : `checkTheStateAndTheRights()` et `checkTheComment()`.
- [config/packages/security.yaml](../../config/packages/security.yaml) : la hiérarchie des rôles et la connexion.
- [tests/Ticket/TransitionMatrixTest.php](../../tests/Ticket/TransitionMatrixTest.php) et [tests/Ticket/TicketIdentityTest.php](../../tests/Ticket/TicketIdentityTest.php).

## Comment lire ce code

### Les droits

| Transition | De → vers | Qui | Commentaire |
|---|---|---|---|
| `take` | new → open | un agent, un responsable | aucun |
| `ask` | open → waiting | l'agent du ticket, un responsable | obligatoire |
| `answer` | waiting → open | le demandeur | obligatoire |
| `resume` | waiting → open | l'agent du ticket, un responsable | obligatoire |
| `resolve` | open → resolved | l'agent du ticket, un responsable | obligatoire |
| `reopen` | resolved → open | le demandeur | obligatoire |
| `close` | resolved → closed | le demandeur, un responsable | facultatif |
| `cancel` | new → cancelled | le demandeur | facultatif |

**En plus**, une règle qui l'emporte sur les rôles : personne ne prend, ne questionne, ne reprend ni ne résout **son propre** ticket, responsable compris.

Les rôles sont `ROLE_USER` (tout membre), `ROLE_AGENT` et `ROLE_MANAGER`, avec la hiérarchie de [security.yaml](../../config/packages/security.yaml) : un responsable est aussi agent, un agent est aussi membre. Le voter ne lit donc pas `getRoles()` mais `RoleHierarchyInterface::getReachableRoleNames()`.

```php
[$granted, $reason] = match (substr($attribute, \strlen(self::PREFIX))) {
    TicketWorkflow::TAKE => [$isAgent, self::AGENT_ONLY],
    TicketWorkflow::ASK, TicketWorkflow::RESUME, TicketWorkflow::RESOLVE => [$isTicketAgent || $isManager, self::TICKET_AGENT_ONLY],
    TicketWorkflow::ANSWER, TicketWorkflow::REOPEN, TicketWorkflow::CANCEL => [$isRequester, self::REQUESTER_ONLY],
    TicketWorkflow::CLOSE => [$isRequester || $isManager, self::REQUESTER_OR_MANAGER],
    default => [false, 'Cette action n\'existe pas.'],
};
```

Chaque ligne donne la décision **et** sa raison, en français. Quand la décision est négative, le voter l'écrit dans le `Vote` qu'il reçoit : `$vote?->addReason($reason)`.

### La garde : une seule raison

```php
#[AsGuardListener('ticket')]
final readonly class TicketGuard
{
    public function __invoke(GuardEvent $event): void
    {
        // … la règle du propre ticket d'abord, puis :
        $decision = new AccessDecision();
        if (!$this->security->isGranted(TicketVoter::PREFIX.$transition, $ticket, $decision)) {
            $reasons = array_merge(...array_map(static fn ($vote) => $vote->reasons, $decision->votes));
            $event->addTransitionBlocker(new TransitionBlocker($reasons[0] ?? $decision->getMessage(), self::DENIED));
        }
    }
}
```

- `#[AsGuardListener('ticket')]` écoute les gardes du workflow `ticket`, pour **toutes** ses transitions. L'écouteur reçoit un `GuardEvent` qui dit quelle transition est demandée.
- `isGranted($attribut, $sujet, $decision)` remplit un `AccessDecision` avec les raisons des voters. Sans ce troisième argument, `isGranted()` répond seulement oui ou non.
- La garde pose **un seul** blocage, de code `denied` ou `own_ticket` : l'utilisateur lit une phrase, pas une liste. Un test le compte (`assertCount(1, $blockers)`).
- La règle du propre ticket passe **avant** le voter. Un responsable qui a ouvert le ticket y est refusé avec « Vous ne pouvez pas traiter votre propre demande. », même si son rôle lui permettrait de résoudre n'importe quel ticket. Ce cas est celui du profil « responsable qui est le demandeur » de [la matrice](08-tester-un-processus.md).

### L'ordre des refus

Une garde ne s'exécute que si l'état permet la transition (voir `Workflow::buildTransitionBlockerListForTransition()`) : quand l'état ne convient pas, le seul blocage est `BLOCKED_BY_MARKING`, et les droits ne sont pas évalués. [TicketDesk](../../src/Ticket/TicketDesk.php) en tire l'ordre des contrôles, après avoir verrouillé le ticket ([fiche 5](05-transaction-et-verrou.md)) :

1. **Le mauvais état d'abord.** « Ce ticket est « Résolu » : cette action n'est plus possible. » C'est le refus le plus utile : la page de la personne n'est plus à jour. Le message anglais du composant n'est jamais affiché.
2. **Puis le droit** (la raison de la garde).
3. **Puis le commentaire** : absent alors qu'il est obligatoire, trop long, ou fait de caractères que la base refuse.

Pourquoi le commentaire n'est pas contrôlé dans une garde : un `GuardEvent` ne reçoit **pas** le contexte de la transition (`apply($ticket, 'ask', ['comment' => '…'])`), alors que l'événement `completed` le reçoit. La garde n'a donc aucun moyen de lire le commentaire. Le contrôle est dans `TicketDesk`, qui le connaît.

### La limite des expressions

Le composant permet aussi d'écrire une garde en **expression**, directement dans la transition :

```yaml
- { name: take, from: new, to: open, guard: "is_granted('ROLE_AGENT')" }
```

(L'attribut `#[Transition]` a aussi un argument `guard`.) Cela demande `symfony/expression-language`, qui n'est pas installé dans ce projet. Pour mesurer ce que cela donne, l'essai a été fait dans la copie jetable de [la fiche 2](02-as-workflow-et-yaml.md) avec ce paquet ajouté, pour un membre qui n'est pas agent. Les deux blocages obtenus :

```text
denied | Seul un agent peut faire cette action.
326a1e9c-0c12-11e8-ba89-0ed5f89f718b | The expression blocks the transition.
```

La première ligne vient de `TicketGuard` : un code du projet, une phrase en français. La seconde vient de l'expression : un code généré, et un message **anglais fixe**, le même pour toutes les gardes en expression. Une expression ne peut pas dire pourquoi elle refuse. Sans configuration supplémentaire, elle ne reçoit que les variables que le composant lui donne (`subject`, `auth_checker` et celles de la sécurité : `GuardListener.php`) ; le CHANGELOG 8.2 permet de lui brancher son propre `ExpressionLanguage`, ce que ce projet n'essaie pas. Elle ne dit pas non plus de phrase différente selon le cas. C'est pourquoi les droits sont dans un voter appelé par un écouteur.

### Comparer deux membres : `Member::is()`

```php
public function is(?self $other): bool
{
    return $this === $other || (null !== $other && null !== $this->id && $this->id === $other->id);
}
```

Le voter et la garde demandent « cette personne est-elle le demandeur ? », le notifieur « est-ce l'auteur ? ». La première version comparait avec `===`. Cela marche tant que le même objet traverse tout le code. Or l'objet qui représente le membre connecté vient de la session, le demandeur du ticket vient de Doctrine : après un `clear()` de l'EntityManager, ou avec un autre EntityManager, ce sont **deux objets pour le même membre**, et `===` répond « non ».

Les deux côtés ne se trompent pas pareil :

- **Côté voter** (« est-ce le demandeur qui répond ? ») : le demandeur est refusé à tort. C'est le côté **sûr** : l'erreur se voit tout de suite, avec un message trompeur.
- **Côté garde** (« est-ce son propre ticket ? ») : la règle ne se déclenche plus, et le voter, lui, accorde `take`, `ask`, `resume` et `resolve` à un agent ou un responsable. Le responsable peut alors **traiter sa propre demande**, sans erreur : c'est le côté **permissif**, silencieux, le pire.

Les tests ne le voyaient pas : tous ceux de la matrice partagent les mêmes objets en mémoire. Un test sur la vraie base ([TicketIdentityTest](../../tests/Ticket/TicketIdentityTest.php)) charge le ticket après avoir vidé l'EntityManager, et vérifie que `assertNotSame($ticket->getRequester(), $this->loggedIn())` : deux objets pour un membre. Mesuré pour ce guide, en remettant `===` à la place de `is()` :

| Où | Test qui échoue |
|---|---|
| dans `TicketGuard` | `TicketIdentityTest::testAManagerStillCannotTakeTheirOwnTicketAfterTheEntityManagerWasCleared` |
| dans `TicketVoter` | `TicketIdentityTest::testTheRequesterCanStillAnswerAfterTheEntityManagerWasCleared` |

`is()` compare les identifiants quand les deux existent. Le piège à éviter : comparer les identifiants **seuls**. Un membre qui n'est pas encore enregistré a un identifiant `null`, et deux `null` seraient égaux : tous les profils de la matrice, qui utilise des membres non enregistrés, deviendraient un seul. `is()` garde donc `===` pour ce cas ([TicketTest](../../tests/Entity/TicketTest.php) : `testTwoUnsavedMembersAreNotTheSameMember`). `TicketActor` ajoute un filet : le membre qui **écrit** dans l'historique est relu par son identifiant (`getReference()`), pas pris tel quel dans la session.

### La connexion

Les droits supposent un utilisateur connecté. `access_control` exige `ROLE_USER` sur tout le site, sauf la route `app_login`. `login_throttling` limite les échecs : `max_attempts: 5` par couple adresse email et adresse IP sur 15 minutes, et une limite plus haute (5 fois plus, `LoginThrottlingFactory`) par adresse IP seule. Un succès remet à zéro le compteur du couple et rend son jeton à celui de l'IP (`DefaultLoginRateLimiter::reset()`) : le script de la [fiche 8](08-tester-un-processus.md) enchaîne douze connexions réussies sans en voir une freinée. Le sixième échec est refusé même avec le bon mot de passe ([LoginTest](../../tests/Controller/LoginTest.php), `testSixthAttemptIsBlockedEvenWithTheRightPassword`).

## À essayer

1. Affichez les gardes du workflow : `php bin/console debug:event-dispatcher workflow.ticket.guard`.
2. Dans `TicketGuard`, remplacez `$ticket->getRequester()->is($user)` par `$ticket->getRequester() === $user` : `php bin/phpunit --filter TicketIdentityTest` échoue sur un seul test. Remettez `is()` (`git checkout src/Ticket/TicketGuard.php`).
3. Lancez `php bin/phpunit --filter TransitionMatrixTest` : 288 cas, dont 18 permis.
4. Connectez-vous comme `emma@example.com` (responsable) et ouvrez un ticket : sur sa propre page, aucune action `take`, `ask`, `resume` ou `resolve` n'est proposée.

## Commandes officielles utilisées

```bash
php bin/console debug:event-dispatcher workflow.ticket.guard
php bin/console debug:container --tag=security.voter
php bin/console make:voter
```

Documentation officielle : [les voters](https://symfony.com/doc/current/security/voters.html) et [les gardes du composant Workflow](https://symfony.com/doc/current/workflow.html#blocking-transitions).

## À retenir

- Quatre contrôles, quatre endroits : l'état (le workflow), le droit (un voter), la règle métier (une garde), le commentaire (le bureau des tickets).
- Une garde pose **une** raison, en français ; une expression ne sait dire que « The expression blocks the transition ».
- L'état d'abord, le droit ensuite, le commentaire en dernier : le refus le plus utile arrive en premier.
- Comparer deux objets de même identité avec `===` échoue sans bruit du côté permissif : `Member::is()`.
- Un test qui partage les mêmes objets en mémoire ne voit pas ce genre d'erreur : il faut un test sur la vraie base.
