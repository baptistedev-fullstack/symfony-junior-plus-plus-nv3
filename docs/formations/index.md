# Guide de formation : Junior++ Nv3

Ce guide accompagne la lecture du code. Vous n'avez rien à écrire : ouvrez chaque fiche à côté des fichiers qu'elle cite et suivez les liens. Chaque fiche propose quelques essais à faire soi-même.

Ce niveau est un outil de suivi de tickets d'assistance. Il a une base PostgreSQL, des comptes avec trois rôles, une file de messages et un serveur d'email de développement (Mailpit). Son centre est le parcours d'un ticket : six états, huit transitions, et ce qu'il faut pour que ce parcours reste juste quand plusieurs personnes agissent en même temps.

## Ce que vous saurez expliquer à la fin

- Pourquoi un ticket est une machine à états et non un workflow, et pourquoi `#[AsWorkflow]` plutôt qu'un `enum` avec un `match`.
- Ce que `#[AsWorkflow]`, `#[Transition]` et `#[Place]` déclarent, et l'équivalent YAML qui décrit la même chose.
- Pourquoi une garde dit **pourquoi** elle refuse, ce qu'une expression en YAML ne sait pas faire, et pourquoi comparer deux membres avec `===` échoue sans bruit.
- Dans quel ordre les événements d'une transition partent, et ce que font `before`, `after` et `!workflow.announce`.
- Pourquoi deux agents qui prennent le même ticket au même instant le prennent tous les deux sans verrou, avec les chiffres, et ce que le verrou change.
- Pourquoi l'historique et l'email en file sont écrits dans la même transaction que l'état.
- Ce qui se passe quand l'envoi d'un email échoue, et les limites qui restent (un email peut partir deux fois, aucun email à l'ouverture, un ticket clos ne se rouvre pas).
- Comment tester un processus par couches, et pourquoi un test qui réussit ne prouve rien tant qu'on ne l'a pas vu échouer.

## Ordre de lecture

Chaque fiche suit le même plan : ce que c'est, pourquoi ça existe, où le voir dans ce projet, comment lire ce code, à essayer, les commandes officielles utilisées, à retenir.

| Ordre | Fiche | Question à laquelle elle répond |
|---|---|---|
| 1 | [La machine à états](01-machine-a-etats.md) | Qu'est-ce qu'un état, une transition, et pourquoi un composant plutôt qu'un `match` ? |
| 2 | [`#[AsWorkflow]` et son équivalent YAML](02-as-workflow-et-yaml.md) | Comment la classe PHP déclare-t-elle le parcours, et qu'écrirait-on en YAML ? |
| 3 | [Les gardes et les voters](03-gardes-et-voters.md) | Qui a le droit de faire quoi, et comment le dit-on à la personne qui est refusée ? |
| 4 | [Les événements et les écouteurs](04-evenements-et-ecouteurs.md) | Que se passe-t-il pendant une transition, et dans quel ordre ? |
| 5 | [La transaction et le verrou](05-transaction-et-verrou.md) | Comment deux personnes qui agissent en même temps ne se marchent-elles pas dessus ? |
| 6 | [Le journal d'audit](06-journal-d-audit.md) | Que garde-t-on de chaque changement, et pourquoi l'écrire avec lui ? |
| 7 | [Les notifications](07-notifications.md) | Comment prévenir sans ralentir, et que faire quand l'envoi échoue ? |
| 8 | [Tester un processus](08-tester-un-processus.md) | Comment prouver un parcours entier, et la documentation avec ? |

Les fiches 1 et 2 posent le modèle ; la 3, les droits ; la 4, les réactions ; les 5 et 6, la fiabilité des écritures ; la 7, la communication ; la 8, la preuve. Lisez la 5 avec le plus d'attention : c'est celle où une erreur ne se voit pas, puisque rien ne plante.

Le dessin du parcours et le tableau des transitions : [docs/diagramme.md](../diagramme.md).

## Le parcours d'un clic sur « Prendre le ticket »

Suivons `POST /tickets/1/take` : Chloé, une agente, prend un ticket « Nouveau » d'Alice. De la page au courriel, fichier par fichier.

### La page et la requête

| Étape | Fichier | Ce qu'il faut y regarder |
|---|---|---|
| 1 | [templates/ticket/show.html.twig](../../templates/ticket/show.html.twig) | Un bouton par action permise, avec `formaction` : l'adresse du bouton donne la transition. Le jeton CSRF est dans le formulaire |
| 2 | [public/index.php](../../public/index.php), [src/Kernel.php](../../src/Kernel.php) | L'entrée de toute requête |
| 3 | [config/packages/security.yaml](../../config/packages/security.yaml) | Le pare-feu : sans connexion, la requête est renvoyée vers `/connexion` ; sinon le membre vient de la session |
| 4 | [src/Controller/TicketController.php](../../src/Controller/TicketController.php) | `transition()` : le ticket est-il visible pour ce membre ([TicketRepository](../../src/Repository/TicketRepository.php)) ? l'action est-elle connue ? le formulaire est-il valide (jeton CSRF) ? Puis `TicketDesk::apply()` |

### Le bureau, sous verrou

| Étape | Fichier | Ce qu'il faut y regarder |
|---|---|---|
| 5 | [src/Ticket/TicketDesk.php](../../src/Ticket/TicketDesk.php) | `apply()` : nettoie le commentaire, ouvre la transaction, relit le ticket **en le verrouillant** ([fiche 5](05-transaction-et-verrou.md)) |
| 6 | [TicketDesk::checkTheStateAndTheRights()](../../src/Ticket/TicketDesk.php) | Demande au workflow la liste des raisons de blocage : l'état d'abord, puis le droit ([fiche 3](03-gardes-et-voters.md)) |
| 7 | [src/Ticket/TicketGuard.php](../../src/Ticket/TicketGuard.php) | La garde : « c'est votre propre ticket » avant tout, puis l'avis du voter |
| 8 | [src/Security/Voter/TicketVoter.php](../../src/Security/Voter/TicketVoter.php) | `ticket.take` : un agent ; la raison du refus sinon |
| 9 | [TicketDesk::checkTheComment()](../../src/Ticket/TicketDesk.php) | `take` n'exige aucun commentaire |

### La transition et ses écouteurs

| Étape | Fichier | Ce qu'il faut y regarder |
|---|---|---|
| 10 | [src/Ticket/TicketWorkflow.php](../../src/Ticket/TicketWorkflow.php), [TicketStatus.php](../../src/Ticket/TicketStatus.php) | La définition : `take` va de `new` à `open` ([fiches 1 et 2](01-machine-a-etats.md)) |
| 11 | [src/Ticket/TicketAssignment.php](../../src/Ticket/TicketAssignment.php) | Écoute `transition` pour `take` seulement : Chloé devient l'agent du ticket |
| 12 | [src/Ticket/TicketHistory.php](../../src/Ticket/TicketHistory.php) | Écoute `completed` : écrit la ligne d'historique, avec l'état d'avant et l'état d'après ([fiche 6](06-journal-d-audit.md)) |
| 13 | [src/Ticket/TicketNotifier.php](../../src/Ticket/TicketNotifier.php) | Écoute `completed`, **après** `TicketHistory` : met en file un message `TicketChanged` par destinataire, aucun si personne n'est à prévenir ([fiche 4](04-evenements-et-ecouteurs.md)) |
| 14 | [src/Message/TicketChanged.php](../../src/Message/TicketChanged.php) | Le message : l'identifiant de la ligne d'historique et celui du destinataire, rien d'autre |

Au bout de `apply()`, Doctrine écrit d'un coup l'état, l'agent, la ligne d'historique et les messages en file, puis valide. Si quelque chose a échoué avant, rien de cela n'existe.

### La réponse, puis l'email

| Étape | Fichier | Ce qu'il faut y regarder |
|---|---|---|
| 15 | [TicketController::transition()](../../src/Controller/TicketController.php) | Un message « Le ticket est maintenant « En cours » », puis une redirection 303 vers la page du ticket. Après un refus, la même redirection avec un message d'erreur |
| 16 | [config/packages/messenger.yaml](../../config/packages/messenger.yaml) | La file `async`, dans la même base ; les nouvelles tentatives ; la file `failed` ([fiche 7](07-notifications.md)) |
| 17 | [compose.yaml](../../compose.yaml) | Le service `worker` lit la file |
| 18 | [src/MessageHandler/SendTicketEmail.php](../../src/MessageHandler/SendTicketEmail.php) | Relit la ligne et le destinataire, vérifie avec `TicketNotifier::recipientsOf()` qu'il fait partie des personnes à prévenir, envoie l'email |
| 19 | [templates/email/ticket_changed.html.twig](../../templates/email/ticket_changed.html.twig) | Le texte de l'email ; le lien mène à la page du ticket |
| 20 | [config/packages/rate_limiter.yaml](../../config/packages/rate_limiter.yaml) | Le worker attend un peu entre deux emails, sans erreur |

### Et si deux agents cliquent en même temps ?

L'étape 5 est celle qui compte : le second attend que le premier ait validé, relit un ticket « En cours », et l'étape 6 le refuse avec « Ce ticket est « En cours » : cette action n'est plus possible. ». Voir [la fiche 5](05-transaction-et-verrou.md).

## Les documents autour

| Document | Contenu |
|---|---|
| [docs/arborescence.md](../arborescence.md) | Chaque dossier et fichier du projet |
| [docs/base-de-donnees.md](../base-de-donnees.md) | Les tables et les données de démonstration |
| [docs/versions.md](../versions.md) | Les versions, et ce que Symfony 8.2 apporte à ce niveau |
| [docs/docker.md](../docker.md) | Les conteneurs, l'ordre de démarrage |
| [docs/ci-cd.md](../ci-cd.md) | La CI et la publication |
| [README.md](../../README.md) | Démarrer, comptes, routes, limites connues |
