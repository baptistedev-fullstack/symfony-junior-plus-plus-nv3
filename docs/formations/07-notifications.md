# 7. Les notifications

## Ce que c'est

Quand un ticket change d'état, la personne concernée reçoit un email : le demandeur quand un agent agit, l'agent quand le demandeur répond. L'email n'est pas envoyé pendant la requête web : le changement d'état met un **message en file** dans la base, et un **worker** (un processus à part) le lit et envoie l'email.

Trois composants Symfony y travaillent :

| Composant | Rôle ici |
|---|---|
| **Messenger** | la file : un message `TicketChanged`, un worker qui le consomme, les nouvelles tentatives |
| **Mailer** | l'envoi de l'email (vers Mailpit en développement) |
| **RateLimiter** | la limite du nombre d'emails envoyés par minute |

## Pourquoi ça existe

Envoyer l'email pendant la requête a deux défauts. D'abord, une panne du serveur d'email ferait échouer le changement d'état, qui n'a pourtant rien à voir. Ensuite, l'agent attendrait la fin de l'envoi avant de voir sa page. Avec une file, la requête est courte, et une panne d'email se rattrape plus tard (le changement d'état est déjà enregistré).

La file est dans **la même base** que les tickets, avec **la même connexion** (`doctrine://default`). C'est ce qui permet le point central de la [fiche 5](05-transaction-et-verrou.md) : le message est écrit dans la transaction du changement d'état. Si elle est annulée, le message l'est aussi ; si elle réussit, le message existe, et la ligne d'historique qu'il désigne aussi.

## Où le voir dans ce projet

- [src/Ticket/TicketNotifier.php](../../src/Ticket/TicketNotifier.php) : qui prévenir, et la mise en file.
- [src/Message/TicketChanged.php](../../src/Message/TicketChanged.php) : le message.
- [src/MessageHandler/SendTicketEmail.php](../../src/MessageHandler/SendTicketEmail.php) : l'envoi.
- [templates/email/ticket_changed.html.twig](../../templates/email/ticket_changed.html.twig) et [ticket_changed.txt.twig](../../templates/email/ticket_changed.txt.twig) : l'email.
- [config/packages/messenger.yaml](../../config/packages/messenger.yaml), [rate_limiter.yaml](../../config/packages/rate_limiter.yaml), [mailer.yaml](../../config/packages/mailer.yaml).
- [compose.yaml](../../compose.yaml) : le service `worker` ([docker.md](../docker.md)).
- [tests/Ticket/TicketNotifierTest.php](../../tests/Ticket/TicketNotifierTest.php), [tests/MessageHandler/SendTicketEmailTest.php](../../tests/MessageHandler/SendTicketEmailTest.php), [tests/Config/MessengerConfigTest.php](../../tests/Config/MessengerConfigTest.php).

## Comment lire ce code

### Qui est prévenu

```php
$recipient = match ($line->getTransition()) {
    TicketWorkflow::TAKE, TicketWorkflow::ASK, TicketWorkflow::RESOLVE => $ticket->getRequester(),
    TicketWorkflow::ANSWER, TicketWorkflow::REOPEN, TicketWorkflow::CLOSE => $ticket->getAgent(),
    default => null,
};
return null === $recipient || $recipient->is($line->getActor()) ? null : $recipient;
```

Le demandeur est prévenu quand un agent agit (`take`, `ask`, `resolve`) ; l'agent du ticket pour `answer`, `reopen` et `close` ; **personne** pour une annulation (`cancel`) ; et jamais l'auteur de l'action. Le destinataire de `close` est donc toujours l'agent : quand c'est un responsable qui clôt, **le demandeur n'est pas prévenu** (voir [Le demandeur n'est pas prévenu d'une clôture](#le-demandeur-nest-pas-prévenu-dune-clôture)). La méthode est `static` : le notifieur l'utilise pour décider de mettre le message en file, et le handler d'email s'en sert pour savoir à qui écrire. La règle n'existe qu'à un endroit. Elle compare avec `Member::is()` ([fiche 3](03-gardes-et-voters.md)).

### Un message léger

```php
final readonly class TicketChanged
{
    public function __construct(public Uuid $eventId) {}
}
```

Le message ne porte que l'**identifiant de la ligne d'historique** ([fiche 6](06-journal-d-audit.md)) : ni adresse email, ni commentaire. Le handler relit tout en base : si le ticket a encore changé entre-temps, l'email reflète la ligne qu'il désigne, et le message gardé dans la file n'expose aucun texte saisi. Si la ligne a disparu, le handler acquitte sans erreur : réessayer ne servirait à rien.

### Le worker

Le service `worker` de [compose.yaml](../../compose.yaml) lance :

```bash
php bin/console messenger:consume async --time-limit=3600 --memory-limit=128M -v
```

Il lit la file `async`, appelle le handler, et **s'arrête de lui-même** au bout d'une heure ou à 128 Mo : Docker le relance (`restart: unless-stopped`), la mémoire ne s'accumule pas. Il garde le code en mémoire : après un changement de code, `docker compose restart worker`.

Il a besoin de la table `messenger_messages`, créée par une migration (`auto_setup=0` : le worker ne crée jamais la table lui-même). **Sans elle, il s'arrête** : c'est pourquoi l'ordre de démarrage est « base, migrations, worker » ([docker.md](../docker.md)). Mesuré : `docker compose up -d --wait worker` avant les migrations échoue avec « container … is unhealthy », et le journal dit `relation "messenger_messages" does not exist`.

### Les nouvelles tentatives

```yaml
retry_strategy:
    max_retries: 5
    delay: 10000
    multiplier: 3
    max_delay: 600000
```

| Réglage | Sens |
|---|---|
| `max_retries: 5` | cinq nouvelles tentatives au plus |
| `delay: 10000` | la première attend 10 000 millisecondes |
| `multiplier: 3` | chaque attente vaut le triple de la précédente |
| `max_delay: 600000` | sans dépasser 600 000 millisecondes (10 minutes) |

Un handler qui lève une exception renvoie le message en file pour plus tard : après 10 s, puis 30 s, 90 s, 270 s, et 600 s (le plafond `max_delay`, 810 s sans lui). Messenger ajoute une variation de 10 % au délai. Au total, environ 17 minutes de panne passent inaperçues. Après la cinquième nouvelle tentative, le message va dans la file `failed` au lieu d'être perdu (`failure_transport: failed`).

Mesuré sur la pile Docker de ce projet, en arrêtant Mailpit (`docker compose stop mailer`), puis en prenant un ticket :

- le changement d'état réussit (la page répond 303 vers le ticket) : la panne d'email ne le concerne pas ;
- le worker écrit « Sending for retry #1 using 10212 ms delay », puis « retry #2 using 27901 ms delay », avec l'erreur « Connection could not be established with host "mailer" » ;
- après `docker compose start mailer`, l'email arrive à la tentative suivante : Mailpit contient un message pour le demandeur, et la table `messenger_messages` est vide.

La file `failed` a sa propre stratégie (`max_retries: 1000000`, 60 s) : par défaut, un message rejoué depuis `failed` y serait supprimé après trois essais, et rejouer pendant une panne perdrait des emails. Elle n'est **pas signée** (pas de `sign: true`) : si elle l'était, après un changement d'`APP_SECRET`, Messenger refuserait la signature des messages gardés. Le message d'origine ne porte qu'un identifiant, mais Messenger y ajoute un `ErrorDetailsStamp` (le texte de l'erreur), et ce texte peut citer l'adresse du destinataire : le serveur d'email peut écrire par exemple « Recipient address rejected » avec l'adresse (observé une fois avec un serveur SMTP de test qui refusait le destinataire, pas relevé dans les journaux de ce niveau). Ne pas signer `failed` est un choix, pas une garantie que la file ne contient rien de personnel.

Pour la regarder : `php bin/console messenger:failed:show`, puis `messenger:failed:retry` ou `messenger:failed:remove`.

### La limite d'envoi et le `rate_limiter`

```yaml
rate_limiter:
    outgoing_email:
        policy: token_bucket
        limit: 5
        rate: { interval: '2 seconds', amount: 1 }
        lock_factory: lock.factory
```

Un hébergeur d'email bloque souvent un expéditeur trop rapide. Le **seau à jetons** (`token_bucket`) laisse partir **5 emails d'un coup** (`limit: 5`, la réserve de départ), puis **un toutes les 2 secondes** (`amount: 1` pour `interval: '2 seconds'`), soit 30 par minute. Il est branché sur le **transport Messenger** : `rate_limiter: outgoing_email` dans `messenger.yaml`. Le worker **attend** entre deux messages au lieu de les refuser.

Symfony 8.2 ajoute aussi une option `rate_limiter` sur les transports du **Mailer** (CHANGELOG de Mailer 8.2). Ce projet ne l'utilise **pas** : quand la limite est dépassée, elle fait échouer l'envoi par une exception (`RateLimitExceededException`), et chaque refus compterait comme une tentative. Après quelques refus, la première vraie panne enverrait le message dans `failed`. L'option `rate_limiter` du transport **Messenger**, elle, existe depuis bien avant la 8.2 (CHANGELOG de Messenger : « rate limited transports »). Un test (`testTheQueueIsLimitedNotTheMailerTransport`) lit la configuration pour garder ce choix.

### La limite des envois

**Déduit de la configuration, non reproduit** : aucun essai avec `--scale worker=2` n'a été fait. Ce qui suit se lit dans le code et les fichiers cités. La limite est **comptée par conteneur**. L'état du seau est gardé dans `cache.rate_limiter` (un cache sur fichiers, dans `var/`), et le verrou qui le protège (`lock.factory`, avec `LOCK_DSN=flock` dans `.env`) est lui aussi un verrou sur fichiers : deux workers lancés dans **deux conteneurs** ont chacun leur `var/` (voir [compose.override.yaml](../../compose.override.yaml)) et chacun leur compteur. Avec `docker compose up --scale worker=2`, la limite de 30 par minute vaut donc **pour chacun**, soit 60 en tout. Un seul worker, comme dans [compose.yaml](../../compose.yaml), la respecte. Partager un compteur entre conteneurs demanderait un cache et un verrou partagés (Redis, ou la base).

### Un email peut partir deux fois

**Déduit du code, non reproduit** : aucun worker n'a été tué pour l'essai. Messenger ne confirme (« acquitte ») un message **qu'après** que le handler a fini (`Worker::preAck()`, dans `symfony/messenger`). Entre l'envoi de l'email et l'acquittement, il y a un court instant. Si le worker est tué à ce moment (arrêt brutal du conteneur, panne de la machine, manque de mémoire), le message est resté « en cours de traitement » dans la table. Il est **livré de nouveau** quand son délai de reprise est écoulé : `redeliver_timeout`, 3 600 secondes par défaut pour le transport Doctrine (`Connection.php` du paquet `symfony/doctrine-messenger`). Le destinataire reçoit alors **deux fois** le même email. Le projet ne le traite pas : le correctif demanderait de noter, côté base, qu'un email a été envoyé.

### Le demandeur n'est pas prévenu d'une clôture

**Lu dans le code** (`TicketNotifier::recipientOf()`, voir plus haut). Pour `close`, le destinataire est toujours `$ticket->getAgent()`. Quand le **demandeur** clôt, l'agent est prévenu. Quand un **responsable** clôt (la règle du voter l'y autorise : demandeur ou responsable), c'est encore l'agent qui est le destinataire : **le demandeur n'est pas prévenu** que son ticket a été clos par un autre. Si le responsable est lui-même l'agent du ticket, personne n'est prévenu (jamais l'auteur de l'action).

Il y a une limite voisine, lue dans la définition du workflow : `closed` n'a aucune transition de sortie. **Un ticket clos ne peut pas être rouvert**, même par le demandeur qui ne voulait pas qu'on le clôt ; `reopen` ne part que de `resolved`.

### Aucun email à l'ouverture

Ouvrir un ticket n'envoie **aucun** email : il n'y a pas de transition (le ticket naît dans l'état `new`), donc pas d'événement `completed`, donc pas de message ([TicketDesk::open()](../../src/Ticket/TicketDesk.php) ne met rien en file). Personne n'est prévenu qu'une demande attend un agent.

## À essayer

1. Démarrez la pile, prenez un ticket « Nouveau » comme `chloe@example.com`, puis ouvrez l'interface de Mailpit (`docker compose port mailer 8025` donne l'adresse) : un email « Ticket n° … » pour le demandeur.
2. Arrêtez Mailpit (`docker compose stop mailer`), prenez un autre ticket, puis `docker compose logs worker` : les nouvelles tentatives. Relancez-le (`docker compose start mailer`) : l'email arrive tout seul. Son adresse change à chaque redémarrage : redemandez-la.
3. Regardez la file : `docker compose exec app php bin/console messenger:stats`.
4. Lancez `php bin/phpunit --filter MessengerConfigTest`.

## Commandes officielles utilisées

```bash
php bin/console messenger:consume async --time-limit=3600 --memory-limit=128M -v
php bin/console messenger:stats
php bin/console messenger:failed:show
php bin/console messenger:failed:retry
php bin/console messenger:failed:remove
php bin/console debug:messenger
docker compose port mailer 8025
```

Documentation officielle : [Messenger](https://symfony.com/doc/current/messenger.html), [Mailer](https://symfony.com/doc/current/mailer.html), [RateLimiter](https://symfony.com/doc/current/rate_limiter.html).

## À retenir

- Le changement d'état met un message en file dans sa propre transaction ; le worker envoie l'email après.
- Sans la table `messenger_messages`, le worker s'arrête : base, migrations, puis worker.
- Les nouvelles tentatives espacent les essais (10 s, 30 s, 90 s…) ; ce qui échoue encore va dans `failed`.
- La limite d'envoi attend au lieu de refuser, et elle est comptée par conteneur.
- Deux limites : un email peut partir deux fois si le worker est tué entre l'envoi et l'acquittement ; ouvrir un ticket n'envoie aucun email.
