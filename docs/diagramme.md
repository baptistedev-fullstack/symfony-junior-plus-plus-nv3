# Le diagramme des états

## L'essentiel

Le parcours d'un ticket est écrit une seule fois, dans [TicketWorkflow.php](../src/Ticket/TicketWorkflow.php). Ce document en donne l'image, et la liste des huit transitions. Ni l'une ni l'autre n'est écrite à la main : le diagramme est la sortie de la commande ci-dessous, recopiée telle quelle, et [DiagramTest](../tests/Docs/DiagramTest.php) échoue si elle diffère du code.

```bash
php bin/console workflow:dump ticket --dump-format=mermaid
```

Avec Docker : `docker compose exec app php bin/console workflow:dump ticket --dump-format=mermaid`. Avec la Symfony CLI : `symfony console workflow:dump ticket --dump-format=mermaid`. La commande n'a besoin ni d'une base de données ni d'un outil à installer : elle lit la définition du workflow dans le conteneur de services. Deux lancements de suite donnent la même sortie (le test le vérifie aussi).

## Le diagramme

```mermaid
graph LR
place0(["new"])
place1(("open"))
place2(("waiting"))
place3(("resolved"))
place4(("closed"))
place5(("cancelled"))
place0-->|"take"|place1
place1-->|"ask"|place2
place2-->|"answer"|place1
place2-->|"resume"|place1
place1-->|"resolve"|place3
place3-->|"reopen"|place1
place3-->|"close"|place4
place0-->|"cancel"|place5
```

GitHub dessine ce bloc. Pour le lire :

- Chaque nœud est un **état**, écrit avec son code (`new`), pas avec son libellé français (« Nouveau »). Le libellé vient de `#[Place(description: …)]` dans [TicketStatus.php](../src/Ticket/TicketStatus.php). Pour le texte d'un état, le dumper Mermaid lit la métadonnée `label` (`MermaidDumper::preparePlace()`), pas `description` : le diagramme garde donc les codes.
- Le nœud aux bords arrondis (`new`) est l'état **initial** : un ticket neuf y commence. Les autres nœuds sont des cercles.
- Chaque flèche est une **transition**, étiquetée par son nom. `open` en reçoit quatre (`take`, `answer`, `resume`, `reopen`) et en émet deux (`ask`, `resolve`) : c'est l'état où le travail se fait. `answer` et `resume` sont deux flèches parallèles, de `waiting` vers `open` : la première est celle du demandeur, la seconde celle de l'agent ([fiche 1](formations/01-machine-a-etats.md#deux-sorties-de-lattente--answer-et-resume)).
- `closed` et `cancelled` n'ont aucune flèche sortante : un ticket clos ou annulé ne bouge plus.
- Le diagramme ne montre ni **qui** a le droit de faire chaque transition ni si un **commentaire** est demandé. Les droits sont dans [la fiche 3](formations/03-gardes-et-voters.md), et le commentaire dans le tableau ci-dessous.

## Les huit transitions

| Transition | De | Vers | Commentaire |
|---|---|---|---|
| `take` | `new` | `open` | aucun |
| `ask` | `open` | `waiting` | obligatoire |
| `answer` | `waiting` | `open` | obligatoire |
| `resume` | `waiting` | `open` | obligatoire |
| `resolve` | `open` | `resolved` | obligatoire |
| `reopen` | `resolved` | `open` | obligatoire |
| `close` | `resolved` | `closed` | facultatif |
| `cancel` | `new` | `cancelled` | facultatif |

[DocsConsistencyTest](../tests/Docs/DocsConsistencyTest.php) compare ce tableau à la définition du workflow (états de départ et d'arrivée de chaque transition) et à `TicketDesk::COMMENT_REQUIRED` (quelles transitions exigent un commentaire). « Aucun » veut dire que la page n'affiche pas de zone de texte pour cette action (c'est `TicketController::actions()` qui le décide). Pour les deux transitions « facultatif », la zone s'affiche et on peut la laisser vide ; la limite de longueur et la zone sans attribut `required` sont expliquées dans [la fiche 5](formations/05-transaction-et-verrou.md).

Il y a **6 états** et **8 transitions**. Combinés avec six profils de personnes, cela donne les 288 cas de [la fiche 8](formations/08-tester-un-processus.md).

## Ce que le test attrape

Les deux contrôles ci-dessus sont des filets, pas des formalités. Un essai fait pour ce guide : ajouter dans `TicketWorkflow` une neuvième transition,

```php
#[Transition(TicketStatus::Waiting, TicketStatus::Cancelled)]
public const string ABANDON = 'abandon';
```

sans toucher à la documentation. Résultat mesuré : `DiagramTest::testDiagramMatchesTheCode` échoue (le diagramme de la doc n'a pas la flèche `abandon`), `DocsConsistencyTest::testTransitionTableMatchesTheWorkflow` échoue aussi (le tableau n'a pas la ligne `abandon`), et un troisième test, `testTheMatrixFiguresAreTheOnesOfTheTest`, relève que la matrice compterait 324 cas au lieu de 288. Le détail des messages est dans [la fiche 8](formations/08-tester-un-processus.md#la-doc-aussi-est-testée). Une fois la constante retirée, les deux tests repassent.

## Pour aller plus loin

- Les autres formats de la même commande : `--dump-format=dot` (Graphviz) et `--dump-format=puml` (PlantUML). Mermaid est celui que GitHub affiche sans outil.
- `--with-metadata` ne change rien à la sortie Mermaid de ce workflow (mesuré : sortie identique), pour la raison donnée plus haut.
- [La fiche 1](formations/01-machine-a-etats.md) explique pourquoi ce parcours est une machine à états, et [la fiche 2](formations/02-as-workflow-et-yaml.md) comment la classe le déclare.
