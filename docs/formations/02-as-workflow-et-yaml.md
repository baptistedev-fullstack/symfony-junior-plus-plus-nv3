# 2. `#[AsWorkflow]` et son équivalent YAML

## Ce que c'est

Avant Symfony 8.2, un workflow se décrivait seulement dans un fichier de configuration. Depuis la 8.2, on peut le décrire **dans une classe PHP**, avec quatre outils (CHANGELOG de `symfony/workflow`, version 8.2) :

| Outil | Se pose sur | Dit |
|---|---|---|
| `#[AsWorkflow]` | la classe | le nom du workflow, ce qu'il gouverne, où il range l'état |
| `#[Transition]` | une constante de la classe | un passage : état de départ, état d'arrivée |
| `#[Place]` | un cas de l'énumération des états | la description d'un état (et, si on veut, son rôle d'état initial) |
| `WorkflowTrait` | la classe | des méthodes prêtes à l'emploi : `can()`, `apply()`, `buildTransitionBlockerList()`, `getEnabledTransitions()`… |

La classe est un service ordinaire : on l'injecte là où l'on a besoin du parcours, avec ses propres méthodes si on en ajoute.

## Pourquoi ça existe

Un workflow écrit en YAML garde les noms d'états et de transitions dans des chaînes, loin du code qui les utilise : une faute de frappe dans un nom ne se voit qu'à l'exécution. Écrit en PHP, le parcours a une constante par transition et un cas d'énumération par état, que l'éditeur et PHPStan comprennent.

Le YAML n'est pas pour autant faux : il est très documenté, et il garde la configuration hors du code. La fiche montre donc les deux, et **prouve** qu'ils décrivent le même parcours.

## Où le voir dans ce projet

- [src/Ticket/TicketWorkflow.php](../../src/Ticket/TicketWorkflow.php) : `#[AsWorkflow]`, huit `#[Transition]`.
- [src/Ticket/TicketStatus.php](../../src/Ticket/TicketStatus.php) : les `#[Place]`.
- [config/services.yaml](../../config/services.yaml) : le bloc `when@test`, qui rend la classe publique pour les tests, et le commentaire sur `#[Required]`.
- [src/Ticket/TicketDesk.php](../../src/Ticket/TicketDesk.php) : la classe `TicketWorkflow` injectée comme n'importe quel service.
- [tests/Ticket/TicketWorkflowTest.php](../../tests/Ticket/TicketWorkflowTest.php) : la définition lue dans le conteneur.

## Comment lire ce code

### Les attributs

```php
#[AsWorkflow(
    name: 'ticket',
    supports: Ticket::class,
    markingProperty: 'status',
    places: TicketStatus::class,
    eventsToDispatch: ['!workflow.announce'],
)]
final class TicketWorkflow
{
    use WorkflowTrait;

    #[Transition(TicketStatus::New, TicketStatus::Open)]
    public const string TAKE = 'take';
    // …
}
```

| Argument | Rôle ici |
|---|---|
| `name: 'ticket'` | Le nom du workflow, celui qu'on donne à `workflow:dump` et aux écouteurs. C'est aussi la valeur par défaut (le nom court de la classe, sans le suffixe `Workflow`, en snake_case) : l'écrire évite de le deviner |
| `supports: Ticket::class` | Les objets qu'il gouverne. Sans `supports` ni `supportStrategy`, le workflow n'est pas ajouté au registre et ne s'utilise que par injection |
| `markingProperty: 'status'` | La propriété du ticket qui garde l'état (par défaut, `marking`) ; le composant appelle `getStatus()` et `setStatus()` |
| `places: TicketStatus::class` | L'énumération des états : chaque cas est un état, chaque état doit être un cas |
| `eventsToDispatch: ['!workflow.announce']` | Tous les événements, sauf `announce` : voir [la fiche 4](04-evenements-et-ecouteurs.md#désactiver-announce) |

Le type n'est pas écrit : c'est `WorkflowType::StateMachine`, la valeur par défaut ([fiche 1](01-machine-a-etats.md)). Le niveau n'utilise ni `auditTrail`, ni `metadata`, ni `description` au niveau du workflow, ni `initialMarking` : la valeur par défaut convient.

### Le trait et son injection

`WorkflowTrait` déclare une méthode `setWorkflow()` marquée `#[Required]`. C'est par elle que le workflow arrive dans la classe : quand `#[AsWorkflow]` est lu, le conteneur appelle `setWorkflow()` avec le bon workflow. Un piège rencontré en test, et écrit dans [services.yaml](../../config/services.yaml) :

```yaml
when@test:
    services:
        App\Ticket\TicketWorkflow:
            autowire: true
            autoconfigure: true
            public: true
```

Les tests ont besoin d'un service **public** pour lire sa définition. Mais redéclarer un service dans un fichier **efface** les `_defaults` du fichier (ici `autowire` et `autoconfigure`). Ce qui compte est `autoconfigure: true` : c'est lui qui fait reconnaître `#[AsWorkflow]` (et les attributs des écouteurs). Essai fait pour ce guide, sur ce bloc :

| On retire… | Résultat |
|---|---|
| `autowire: true` | Tout passe : `autowire` n'est pas nécessaire au workflow |
| `autoconfigure: true` | Le conteneur refuse de se compiler : `Cannot autowire service "App\Ticket\TicketWorkflow": argument "$workflow" of method "setWorkflow()" references interface "Symfony\Component\Workflow\WorkflowInterface"…` |
| les deux | Le conteneur se compile, et l'erreur n'arrive qu'à l'usage : `Typed property App\Ticket\TicketWorkflow::$workflow must not be accessed before initialization` |

Le troisième cas est le piège : rien ne dit, à la compilation, que le workflow est resté vide.

### Les écouteurs : le nom du workflow

Depuis la 8.2, un attribut `#[As*Listener]` posé sur une classe qui porte `#[AsWorkflow]` écoute **le workflow de cette classe** par défaut. Les écouteurs du projet sont dans d'autres classes (`TicketGuard`, `TicketHistory`, `TicketNotifier`, `TicketAssignment`) : ils nomment le workflow, `#[AsGuardListener('ticket')]`.

## L'équivalent YAML complet

Le même parcours, en configuration. Le fichier `config/packages/workflow.yaml` :

```yaml
workflow:
    ticket:
        type: state_machine
        supports: [App\Entity\Ticket]
        marking_store:
            type: method
            property: status
        initial_marking: new
        events_to_dispatch: ['!workflow.announce']
        places:
            - { name: new, metadata: { description: Nouveau } }
            - { name: open, metadata: { description: En cours } }
            - { name: waiting, metadata: { description: En attente } }
            - { name: resolved, metadata: { description: Résolu } }
            - { name: closed, metadata: { description: Clos } }
            - { name: cancelled, metadata: { description: Annulé } }
        transitions:
            - { name: take, from: new, to: open }
            - { name: ask, from: open, to: waiting }
            - { name: answer, from: waiting, to: open }
            - { name: resume, from: waiting, to: open }
            - { name: resolve, from: open, to: resolved }
            - { name: reopen, from: resolved, to: open }
            - { name: close, from: resolved, to: closed }
            - { name: cancel, from: new, to: cancelled }
```

Trois changements dans le reste du code :

1. **`TicketWorkflow` ne porte plus aucun attribut** `#[AsWorkflow]` ni `#[Transition]` : il garde `use WorkflowTrait`, ses huit constantes de noms et le tableau `LABELS` (le reste du code s'en sert).
2. **Rien n'injecte plus le workflow** dans la classe : on le lui donne dans `config/services.yaml`.

   ```yaml
   App\Ticket\TicketWorkflow:
       calls:
           - setWorkflow: ['@state_machine.ticket']
   ```

   Le bloc `when@test` qui redéclare `TicketWorkflow` reçoit la même ligne `calls`.
3. **Les états de l'énumération** gardent leurs `#[Place(description: …)]`, car `TicketStatus::label()` les lit par réflexion. Dans la configuration, les mêmes mots sont donc écrits deux fois (la clé `metadata`). Avec les attributs, il n'y a qu'une seule copie.

### La preuve que c'est le même parcours

L'affirmation « équivalent » est vérifiée dans une **copie jetable** du projet, jamais dans le dépôt :

1. copie du dossier du projet (hors `.git` et `var/`) ;
2. retrait des attributs de `TicketWorkflow`, ajout de `workflow.yaml` et des lignes `calls` ci-dessus ;
3. un petit script démarre le noyau de test dans chaque version et affiche, en JSON, tout ce que le workflow sait de lui-même. Les deux sorties sont comparées.

Le script (jetable, non versionné) :

```php
<?php
// php definition.php, lancé à la racine de chaque version du projet
require getcwd().'/vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->bootEnv(getcwd().'/.env');
$kernel = new App\Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$workflow = $container->get('state_machine.ticket');
if ($workflow instanceof Symfony\Component\Workflow\Debug\TraceableWorkflow) {
    $workflow = (new ReflectionProperty($workflow, 'workflow'))->getValue($workflow);
}
$definition = $workflow->getDefinition();
$metadata = $workflow->getMetadataStore();
$store = $workflow->getMarkingStore();
echo json_encode([
    'class' => $workflow::class,
    'places' => array_values($definition->getPlaces()),
    'initial' => $definition->getInitialPlaces(),
    'workflow_metadata' => $metadata->getWorkflowMetadata(),
    'place_metadata' => array_map(fn ($place) => $metadata->getPlaceMetadata($place), array_values($definition->getPlaces())),
    'transitions' => array_map(fn ($t) => [$t->getName(), $t->getFroms(), $t->getTos(), $metadata->getTransitionMetadata($t)], $definition->getTransitions()),
    'marking_store' => [$store::class, (new ReflectionProperty($store, 'property'))->getValue($store), (new ReflectionProperty($store, 'singleState'))->getValue($store)],
    'registry_finds' => $container->get('workflow.registry')->get(new App\Entity\Ticket('t', 'd', new App\Entity\Member('a@example.com', 'A'), new DateTimeImmutable()))->getName(),
    'events_to_dispatch' => (new ReflectionProperty(Symfony\Component\Workflow\Workflow::class, 'eventsToDispatch'))->getValue($workflow),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
```

Résultat mesuré, refait avec la transition `resume` : `diff` ne trouve **aucune différence** entre les deux sorties (129 lignes) : même classe (`StateMachine`), mêmes six états, même état initial, mêmes descriptions, mêmes huit transitions avec les mêmes départs et arrivées, même magasin d'état (`MethodMarkingStore`, propriété `status`, un seul état), même workflow trouvé pour un `Ticket`, mêmes événements diffusés (tous, sauf `announce`).

Deux contrôles plus loin :

- **Le contrôle peut échouer.** Dans la copie, changer `description: Clos` en `description: Fermé` fait apparaître la différence (`"description": "Clos"` contre `"description": "Fermé"`). Un piège rencontré en le faisant : Symfony recompile le conteneur quand un fichier de configuration est **plus récent** que le cache. Remettre l'ancien fichier à la main (un `mv` conserve la date ancienne) ne recompile rien, et le script lit l'ancien conteneur. `touch` sur le fichier, ou `cache:clear`, règle cela.
- **Toute la suite de tests passe dans la copie** : 604 tests (toute la suite au moment de l'essai), sans dépréciation. Les tests du workflow, des gardes, de l'historique, du verrou, des pages et des emails ne voient pas la différence entre les deux façons de déclarer.

Ce que la comparaison ne couvre pas : le journal d'audit du composant (`auditTrail`, désactivé ici) et ce qui ne se lit pas dans la définition.

### Ce que le YAML sait faire de plus, et pourquoi le projet ne l'utilise pas

Une transition peut y porter une garde écrite en expression (`guard: "is_granted('ROLE_AGENT')"`), et l'attribut `#[Transition]` accepte aussi un argument `guard`. Elle demande le composant `symfony/expression-language`, qui n'est pas installé, et elle ne sait pas dire **pourquoi** elle refuse : voir [la fiche 3](03-gardes-et-voters.md#la-limite-des-expressions).

## À essayer

1. Lisez la définition que le composant a construite : `php bin/console workflow:dump ticket --dump-format=mermaid`. Elle est identique, que le parcours vienne des attributs ou du YAML.
2. Refaites la preuve : copiez le projet dans un dossier à part, retirez les attributs de `TicketWorkflow`, ajoutez le fichier YAML et les lignes `calls`, lancez `php bin/console lint:container`, puis `php bin/phpunit` dans la copie. Supprimez la copie ensuite.
3. Dans la copie seulement, retirez `autoconfigure: true` du bloc `when@test` de `services.yaml` (version avec attributs) et lancez `php bin/phpunit --filter TicketWorkflowTest` : le conteneur refuse de se compiler, avec le message du tableau ci-dessus. Retirez aussi `autowire: true` : l'erreur change, et ne vient plus qu'à l'usage.

## Commandes officielles utilisées

```bash
php bin/console workflow:dump ticket --dump-format=mermaid
php bin/console lint:container
php bin/console cache:clear
```

Documentation officielle : [le composant Workflow](https://symfony.com/doc/current/workflow.html) et [sa configuration](https://symfony.com/doc/current/reference/configuration/framework.html#workflows).

## À retenir

- `#[AsWorkflow]` et `#[Transition]` déclarent le parcours dans une classe PHP ; `#[Place]` décrit les états ; `WorkflowTrait` apporte les méthodes.
- Le YAML décrit le même parcours : c'est mesuré, par une comparaison de la définition complète et par toute la suite de tests.
- Un attribut `#[As*Listener]` n'écoute le workflow de sa classe par défaut que si cette classe porte `#[AsWorkflow]` : les écouteurs des autres classes nomment le workflow.
- Redéclarer un service dans une configuration efface les `_defaults` : sans `autoconfigure`, `#[AsWorkflow]` n'est pas lu et le workflow n'est jamais injecté.
