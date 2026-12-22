#!/usr/bin/env bash
# Usage : bash tests/verifier-tickets.sh
#
# La preuve du niveau : le parcours réel d'un ticket, en prod, sur le vrai serveur, avec de vraies sessions, de vrais
# jetons CSRF et de vraies pannes. Les tests PHPUnit n'utilisent ni FrankenPHP, ni le noyau de prod, ni le worker, ni
# Mailpit ; ici, c'est l'image telle qu'elle est construite.
#
# Il construit l'image, puis lance dans un projet Compose à lui (« junior-plus-plus-nv3-verif », jamais celui de la
# machine de développement : ses conteneurs et ses volumes restent intacts) la base, Mailpit, le site et le worker :
# APP_ENV=prod, APP_DEBUG=0, APP_SECRET tiré au hasard à chaque lancement (jamais écrit dans un fichier),
# FrankenPHP en mode worker (seize workers). Le site écoute sur un port libre de 127.0.0.1, la base et Mailpit sur des
# ports choisis par Docker. Les données de démonstration sont chargées avec l'environnement de dev, dans le conteneur de
# prod (orm-fixtures est un paquet de dev, absent des bundles de prod).
#
# Dans l'ordre :
#   0. un APP_SECRET vide ou égal à celui de dev : la prod refuse de démarrer ; la prod est bien la prod ;
#   1. la protection CSRF de la connexion refuse un envoi sans Origin ; douze connexions de suite (cinq de Chloé, cinq de
#      David, dix sessions, puis celles d'Alice et de Bob) ne sont pas freinées : seuls les échecs comptent pour login_throttling ;
#   2. Alice ouvre un ticket ; dix sessions le prennent en même temps (curl --parallel) : une seule ligne d'historique,
#      un seul agent, neuf refus ; répété ESSAIS_PRISES fois (3 par défaut) sur des tickets neufs ;
#   3. un email à Alice dans Mailpit, un seul (deux lectures, à quelques secondes d'écart) ; le lien de l'email mène à la
#      page du ticket ; ni l'agent ni l'auteur n'en reçoit ;
#   4. Bob reçoit 404 sur le ticket d'Alice, comme sur un numéro qui n'existe pas ; un jeton faux est refusé ;
#   5. précision, réponse, résolution et clôture, avec l'email attendu à chaque fois ; puis une clôture par la
#      responsable (le demandeur et l'agent reçoivent un email chacun, la responsable aucun), puis une reprise sans
#      réponse (le demandeur est prévenu ; « Répondre » et « Reprendre sans réponse » ne vont jamais à la même personne) ;
#   6. un refus, puis la requête suivante servie par le même processus FrankenPHP (un seul worker) réussit ;
#   7. worker arrêté pendant un changement d'état, puis relancé : l'email arrive ;
#   8. Mailpit arrêté pendant un changement d'état : le changement réussit vite, et l'email part au retour.
#
# Chaque contrôle est affiché. Le premier écart arrête le script (code 1) avec la valeur attendue et la valeur reçue.
# Chaque attente est bornée. À la fin, même après un échec ou Ctrl+C, il supprime ses conteneurs, ses volumes et son
# réseau (docker compose -p junior-plus-plus-nv3-verif --profile solo down -v), puis vérifie qu'il n'en reste rien et rien d'autre.
# Variables : ESSAIS_PRISES (nombre de répétitions de l'étape 2, 3 par défaut), VERIF_PROJET (nom du projet Compose),
# VERIF_GARDER=1 (ne supprime rien à la fin, pour enquêter ; le script dit alors comment tout supprimer).
# Compatible bash 3.2 (macOS) et Ubuntu 24.04. Demande docker compose 2.24 ou plus, curl 7.71 ou plus, jq et awk.
set -u
# Copie de la sortie d'erreur d'origine : le nettoyage y écrit même si un signal tombe pendant une commande redirigée.
exec 3>&2
# Les nombres décimaux (durées de curl) s'écrivent avec un point, quelle que soit la langue de la machine.
export LC_ALL=C

# docker compose lit le compose.yaml du projet, d'où que le script soit lancé.
cd "$(dirname "$0")/.." || exit 1

projet="${VERIF_PROJET:-junior-plus-plus-nv3-verif}"
essais_prises="${ESSAIS_PRISES:-3}"
mot_de_passe='motdepasse'

# Le script efface des volumes : il n'accepte que son propre nom, avec au plus un suffixe (-[a-z0-9]+), jamais une liste de
# noms interdits.
if ! [[ "$projet" =~ ^junior-plus-plus-nv3-verif(-[a-z0-9]+)?$ ]]; then
  echo "ÉCHEC : le projet « $projet » n'est pas à ce script : seul junior-plus-plus-nv3-verif, éventuellement suivi de -[a-z0-9]+, est accepté." >&2
  exit 1
fi

dossier="$(mktemp -d)" || { echo "ÉCHEC : mktemp a échoué." >&2; exit 1; }
demarre=non
debut_script=$SECONDS

dc() {
  docker compose -p "$projet" -f compose.yaml -f tests/compose.prod.yaml "$@" < /dev/null
}

# Ce qui reste du projet, par l'étiquette de Compose : conteneurs, volumes, réseaux. Vide si tout est supprimé.
restes() {
  filtre="label=com.docker.compose.project=$projet"
  docker ps -a --filter "$filtre" --format 'conteneur {{.Names}}' || return 1
  docker volume ls --filter "$filtre" --format 'volume {{.Name}}' || return 1
  docker network ls --filter "$filtre" --format 'réseau {{.Name}}' || return 1
}

# Supprime le projet, profil solo compris (sans lui, Compose laisse app-solo), puis vérifie qu'il ne reste rien.
supprimer_projet() {
  dc --profile solo down -v --remove-orphans > "$dossier/arret" 2>&1 || { cat "$dossier/arret" >&2; return 1; }
  # Un démon arrêté ne doit pas passer pour « rien ne reste ».
  reste="$(restes)" || { echo "docker n'a pas répondu : impossible de vérifier ce qui reste du projet." >&2; return 1; }
  [ -z "$reste" ] || { echo "$reste" >&2; return 1; }
}

echec() {
  echo "ÉCHEC : $1" >&2
  shift
  for ligne in "$@"; do
    echo "  $ligne" >&2
  done
  exit 1
}

verifier() {
  [ "$3" = "$2" ] || echec "$1" "attendu : $2" "reçu    : $3"
  echo "OK : $1 -> $2"
}

# Le code de sortie reste celui du script, sauf si le nettoyage échoue après un succès.
nettoyer() {
  code=$?
  # Si un signal est tombé pendant une commande redirigée vers un fichier, les messages iraient dans ce fichier.
  exec >&3 2>&3
  # Un second Ctrl+C n'interrompt pas le nettoyage.
  trap '' INT TERM HUP
  trap - EXIT
  if [ "$demarre" = oui ]; then
    if [ "$code" -ne 0 ]; then
      echo "--- journaux du site et du worker (dernières lignes)" >&2
      dc logs --no-color --no-log-prefix --tail 25 app worker >&2 2>&1
    fi
    if [ "${VERIF_GARDER:-}" = 1 ]; then
      echo "VERIF_GARDER=1 : le projet « $projet » est gardé. Pour tout supprimer : docker compose -p $projet --profile solo down -v --remove-orphans" >&2
    else
      supprimer_projet \
        || { echo "ÉCHEC : il reste des éléments du projet « $projet » (listés ci-dessus) : docker compose -p $projet --profile solo down -v --remove-orphans" >&2; [ "$code" -ne 0 ] || code=1; }
    fi
  fi
  rm -rf "$dossier"
  exit "$code"
}
trap nettoyer EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP

for outil in docker curl jq awk od; do
  command -v "$outil" > /dev/null || echec "« $outil » est introuvable : installez-le."
done

aleatoire() {
  od -An -N16 -tx1 /dev/urandom | tr -d ' \n'
}

# Un port libre de 127.0.0.1 entre 18000 et 18999 : le site l'écoute, et DEFAULT_URI (le début des liens des emails) le suit.
port_libre() {
  for _ in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15 16 17 18 19 20; do
    candidat=$((18000 + $(od -An -N2 -tu2 /dev/urandom | tr -d ' ') % 1000))
    if ! (exec 3<> "/dev/tcp/127.0.0.1/$candidat") 2> /dev/null; then
      echo "$candidat"
      return 0
    fi
  done
  return 1
}

# Les secondes écoulées depuis l'instant noté ($SECONDS).
duree_depuis() {
  echo $((SECONDS - $1))
}

# Un nombre de secondes est-il inférieur à une borne ? (awk : bash 3.2 ne calcule pas en décimal.)
moins_de() {
  awk -v a="$1" -v b="$2" 'BEGIN { exit !(a < b) }'
}

sql() {
  dc exec -T database psql -U app -d app -v ON_ERROR_STOP=1 -qtA -c "$1"
}

# -- HTTP : de vraies sessions (un fichier de cookies par membre), avec l'en-tête Origin d'un navigateur.
# get <jar> <chemin>  -> $statut, $entetes (fichier), $corps (fichier)
# post <jar> <chemin> <champ=valeur>...  -> idem, sans suivre la redirection
# Le jar est lu et écrit : l'identifiant de session et ses changements sont gardés.
get() {
  jar="$1"
  chemin="$2"
  statut="$(curl --silent --show-error --max-time 30 --cookie "$jar" --cookie-jar "$jar" \
    --dump-header "$dossier/entetes" --output "$dossier/corps" --write-out '%{http_code}' "$site$chemin")" \
    || echec "GET $chemin : curl a échoué (code $?)."
}

post() {
  jar="$1"
  chemin="$2"
  shift 2
  arguments=()
  for champ in "$@"; do
    arguments+=(--data-urlencode "$champ")
  done
  statut="$(curl --silent --show-error --max-time 30 --cookie "$jar" --cookie-jar "$jar" --header "Origin: $site" \
    --dump-header "$dossier/entetes" --output "$dossier/corps" --write-out '%{http_code}' \
    "${arguments[@]}" "$site$chemin")" \
    || echec "POST $chemin : curl a échoué (code $?)."
}

# La valeur d'un champ caché du formulaire de la dernière page lue : champ <nom>
champ() {
  sed -n 's/.*name="'"$(printf '%s' "$1" | sed 's/[][]/\\&/g')"'"[^>]*value="\([^"]*\)".*/\1/p' "$dossier/corps" | head -n 1
}

# L'en-tête Location de la dernière réponse, sans l'adresse du site : « /tickets/12 ».
emplacement() {
  sed -n 's/^[Ll]ocation: *\([^[:cntrl:]]*\).*/\1/p' "$dossier/entetes" | head -n 1 | sed "s|^$site||"
}

decoder() {
  sed "s/&#039;/'/g; s/&amp;/\&/g; s/&quot;/\"/g; s/&lt;/</g; s/&gt;/>/g"
}

# Le texte du message flash <success|error> de la dernière page lue, sans balise.
flash() {
  grep -o '<p class="flash flash-'"$1"'"[^>]*>.*</p>' "$dossier/corps" | sed 's/<[^>]*>//g; s/^ *Erreur : *//' | decoder | head -n 1
}

# connecter <jar> <email>
connecter() {
  rm -f "$1"
  get "$1" /connexion
  [ "$statut" = 200 ] || echec "page de connexion de $2" "attendu : 200" "reçu    : $statut"
  jeton="$(champ _csrf_token)"
  [ -n "$jeton" ] || echec "le jeton de la page de connexion est introuvable."
  post "$1" /connexion "_username=$2" "_password=$mot_de_passe" "_csrf_token=$jeton"
  [ "$statut" = 302 ] && [ "$(emplacement)" = /tickets ] \
    || echec "connexion de $2" "attendu : 302 vers /tickets" "reçu    : $statut vers $(emplacement)"
}

# ouvrir <jar> <titre> -> $ticket (identifiant)
ouvrir() {
  get "$1" /tickets/nouveau
  jeton="$(champ 'ticket[_token]')"
  [ -n "$jeton" ] || echec "le jeton du formulaire d'ouverture est introuvable."
  post "$1" /tickets/nouveau "ticket[title]=$2" "ticket[description]=Ouvert par tests/verifier-tickets.sh." "ticket[_token]=$jeton"
  [ "$statut" = 303 ] || echec "ouverture du ticket « $2 »" "attendu : 303" "reçu    : $statut"
  ticket="$(emplacement | sed -n 's|.*/tickets/\([0-9][0-9]*\)$|\1|p')"
  [ -n "$ticket" ] || echec "ouverture du ticket « $2 »" "attendu : une adresse /tickets/<numéro>" "reçu    : $(emplacement)"
}

# agir <jar> <ticket> <transition> <commentaire> <état attendu> : la page propose le bouton, le formulaire réussit,
# la page suivante annonce le nouvel état. Laisse la durée de l'envoi dans $duree_envoi.
agir() {
  get "$1" "/tickets/$2"
  verifier "page du ticket $2 avant « $3 »" 200 "$statut"
  grep -q "formaction=\"/tickets/$2/$3\"" "$dossier/corps" || echec "bouton « $3 » sur le ticket $2" "attendu : le bouton est proposé" "reçu    : absent"
  jeton="$(champ 'transition[_token]')"
  duree_envoi="$(curl --silent --show-error --max-time 30 --cookie "$1" --cookie-jar "$1" --header "Origin: $site" \
    --dump-header "$dossier/entetes" --output "$dossier/corps" --write-out '%{http_code} %{time_total}' \
    --data-urlencode "transition[comment]=$4" --data-urlencode "transition[_token]=$jeton" "$site/tickets/$2/$3")" \
    || echec "POST $3 sur le ticket $2 : curl a échoué (code $?)."
  statut="${duree_envoi%% *}"
  duree_envoi="${duree_envoi##* }"
  verifier "$3 sur le ticket $2 : redirection" "303 /tickets/$2" "$statut $(emplacement)"
  get "$1" "/tickets/$2"
  verifier "$3 sur le ticket $2 : message" "Le ticket est maintenant « $5 »." "$(flash success)"
}

# -- Mailpit : lu par son API, sur le port choisi par Docker (il change à chaque redémarrage du service).
adresse_mailpit() {
  mailpit="$(dc port mailer 8025)" || echec "le port de Mailpit est introuvable."
  mailpit="http://${mailpit/0.0.0.0/127.0.0.1}"
}

# compter_emails <destinataire> <ticket> -> $emails. Échoue si Mailpit ne répond pas : ce n'est pas « 0 email ».
compter_emails() {
  reponse="$(curl --silent --show-error --fail --max-time 10 --get --data-urlencode "query=to:$1 subject:\"Ticket n° $2 :\"" "$mailpit/api/v1/search")" \
    || echec "Mailpit ne répond pas sur $mailpit." "Voir : docker compose -p $projet logs mailer"
  emails="$(printf '%s' "$reponse" | jq -er '.messages_count')" || echec "réponse de Mailpit illisible" "attendu : messages_count" "reçu    : $reponse"
}

# emails_du_ticket <ticket> : tous les emails du ticket, quel que soit le destinataire (aucun filtre « to: »).
emails_du_ticket() {
  reponse="$(curl --silent --show-error --fail --max-time 10 --get --data-urlencode "query=subject:\"Ticket n° $1 :\"" "$mailpit/api/v1/search")" \
    || echec "Mailpit ne répond pas sur $mailpit." "Voir : docker compose -p $projet logs mailer"
  emails="$(printf '%s' "$reponse" | jq -er '.messages_count')" || echec "réponse de Mailpit illisible" "attendu : messages_count" "reçu    : $reponse"
}

# attendre_email <destinataire> <ticket> <nombre attendu> <secondes au plus> : le nombre est atteint, sans le dépasser.
attendre_email() {
  depart=$SECONDS
  while compter_emails "$1" "$2"; [ "$emails" -lt "$3" ]; do
    [ $((SECONDS - depart)) -lt "$4" ] \
      || echec "emails de $1 pour le ticket $2" "attendu : $3 en moins de $4 secondes" "reçu    : $emails" "Voir : docker compose -p $projet logs worker"
    sleep 1
  done
  attente_email=$((SECONDS - depart))
}

# Le même contrôle, plus tard : « un seul » ne se prouve qu'après avoir laissé au worker le temps de se tromper.
relire_emails() {
  sleep "$4"
  compter_emails "$1" "$2"
  verifier "emails de $1 pour le ticket $2, relus $4 s plus tard" "$3" "$emails"
}

file_attente() {
  sql "SELECT count(*) FROM messenger_messages WHERE queue_name = 'default'"
}

# threads_worker <fichier> : les fils worker de FrankenPHP et leur nombre de requêtes, par l'API d'administration du conteneur.
threads_worker() {
  dc exec -T "${2:-app}" curl --silent --show-error --fail --max-time 5 http://localhost:2019/frankenphp/threads \
    | jq -c '[.ThreadDebugStates[] | select(.Name | startswith("Worker")) | {i: .Index, etat: .State, n: .RequestCount}]' > "$1" \
    || echec "l'état des fils de FrankenPHP est illisible."
}

# ============================================================================================================
echo "== Préparation =="
APP_PORT="$(port_libre)" || echec "aucun port libre entre 18000 et 18999."
APP_SECRET="$(aleatoire)"
export APP_PORT APP_SECRET COMPOSE_PROJECT_NAME="$projet"
site="http://127.0.0.1:$APP_PORT"

if [ -n "$(restes)" ]; then
  echo "Un lancement précédent a laissé le projet Compose « $projet » (le seul de ce script ; votre projet de développement n'est pas touché) : suppression de ses conteneurs et de ses volumes."
  demarre=oui
  supprimer_projet || echec "le projet « $projet » n'a pas pu être supprimé (restes listés ci-dessus)."
fi
demarre=oui

debut=$SECONDS
dc up -d --build --wait database mailer app > "$dossier/demarrage" 2>&1 || { cat "$dossier/demarrage" >&2; echec "le site n'a pas démarré."; }
echo "OK : image construite, base, Mailpit et site démarrés en $(duree_depuis "$debut") s, projet « $projet », site sur $site"
adresse_mailpit

dc exec -T app php bin/console doctrine:migrations:migrate --no-interaction > "$dossier/migrations" 2>&1 \
  || { cat "$dossier/migrations" >&2; echec "les migrations ont échoué."; }
# orm-fixtures est un paquet de dev, absent des bundles de prod : les données de démonstration se chargent avec le noyau
# de dev, dans le même conteneur, sur la même base.
dc exec -T -e APP_ENV=dev -e APP_DEBUG=1 app php bin/console doctrine:fixtures:load --no-interaction > "$dossier/fixtures" 2>&1 \
  || { cat "$dossier/fixtures" >&2; echec "les données de démonstration n'ont pas pu être chargées."; }
dc up -d --wait worker > "$dossier/demarrage" 2>&1 || { cat "$dossier/demarrage" >&2; echec "le worker n'a pas démarré."; }
curl --silent --show-error --fail --max-time 10 --request DELETE "$mailpit/api/v1/messages" > /dev/null || echec "Mailpit n'a pas pu être vidé."
verifier "membres chargés" 5 "$(sql 'SELECT count(*) FROM member')"

echo "== 0. La prod est la prod =="
verifier "APP_ENV du site" prod "$(dc exec -T app printenv APP_ENV)"
verifier "APP_DEBUG du site" 0 "$(dc exec -T app printenv APP_DEBUG)"
verifier "APP_ENV du worker" prod "$(dc exec -T worker printenv APP_ENV)"
get "$dossier/anonyme" /connexion
verifier "page de connexion" 200 "$statut"
grep -qi '^x-debug-token' "$dossier/entetes" && echec "X-Debug-Token en prod" "attendu : aucun en-tête de profileur" "reçu    : présent"
echo "OK : aucun en-tête du profileur"
get "$dossier/anonyme" /cette-page-n-existe-pas
grep -q 'Exception\|Stack Trace' "$dossier/corps" && echec "page 404 en prod" "attendu : la page d'erreur du site" "reçu    : une page de debug"
verifier "page inconnue d'un anonyme" 404 "$statut"
echo "OK : la page 404 est celle du site, sans trace de debug"
mode="$(dc exec -T app curl --silent --show-error --fail --max-time 5 http://localhost:2019/frankenphp/threads | jq -r '[.ThreadDebugStates[] | select(.Name | startswith("Worker"))] | length')" \
  || echec "l'état des fils de FrankenPHP est illisible."
verifier "fils worker de FrankenPHP (mode worker actif)" 16 "$mode"
# Le secret de dev, public, est refusé ; un secret vide aussi ; le nôtre est accepté (le site tourne).
secret_dev="$(sed -n 's/^APP_SECRET=\(.*\)$/\1/p' .env.dev | head -n 1)"
[ -n "$secret_dev" ] || echec "la valeur de dev de APP_SECRET est introuvable dans .env.dev."
for essai in "$secret_dev" ""; do
  if dc run --rm --no-deps -T -e "APP_SECRET=$essai" app true > "$dossier/refus" 2>&1; then
    echec "démarrage de prod avec un APP_SECRET de dev ou vide" "attendu : refus" "reçu    : le conteneur a démarré"
  fi
  grep -q 'démarrage en prod refusé' "$dossier/refus" || echec "message du refus" "attendu : « démarrage en prod refusé »" "reçu    : $(cat "$dossier/refus")"
done
echo "OK : la prod refuse de démarrer avec le secret de dev, ou sans secret"

echo "== 1. Connexions =="
# Sans Origin, la protection CSRF sans état de la connexion refuse l'envoi : aucune session n'est ouverte. Vrai compte, bon
# mot de passe, bon jeton : seule l'absence d'Origin explique le refus (la connexion d'Alice, plus bas, sert de témoin).
get "$dossier/csrf" /connexion
jeton="$(champ _csrf_token)"
statut="$(curl --silent --show-error --max-time 30 --cookie "$dossier/csrf" --cookie-jar "$dossier/csrf" --output /dev/null --write-out '%{http_code}' \
  --data-urlencode '_username=alice@example.com' --data-urlencode "_password=$mot_de_passe" --data-urlencode "_csrf_token=$jeton" "$site/connexion")" || echec "POST sans Origin : curl a échoué."
get "$dossier/csrf" /tickets
verifier "envoi de la connexion sans Origin : pas de session" "302 /connexion" "$statut $(emplacement)"

# Douze connexions de suite (dix sessions, puis celles d'Alice et de Bob) depuis la même adresse : seuls les échecs comptent pour login_throttling.
for numero in 1 2 3 4 5; do
  connecter "$dossier/chloe$numero" chloe@example.com
  connecter "$dossier/david$numero" david@example.com
done
connecter "$dossier/alice" alice@example.com
connecter "$dossier/bob" bob@example.com
echo "OK : douze connexions de suite, aucune freinée (cinq de Chloé et cinq de David, dix sessions distinctes)"

sessions=""
for numero in 1 2 3 4 5; do
  sessions="$sessions chloe$numero david$numero"
done
chloe_david() {
  # Le courriel d'une session : chloe3 -> chloe@example.com
  echo "${1%[0-9]}@example.com"
}

echo "== 2. Dix prises simultanées, ESSAIS_PRISES = $essais_prises =="
ticket_prise=''
agent_prise=''
essai=1
while [ "$essai" -le "$essais_prises" ]; do
  ouvrir "$dossier/alice" "Contrôle prise $essai $(basename "$dossier")"
  verifier "essai $essai : le ticket $ticket est ouvert, état" new "$(sql "SELECT status FROM ticket WHERE id = $ticket")"

  # Les dix sessions lisent la page en même temps : chaque fil de FrankenPHP est chaud, et chaque jeton est lu.
  : > "$dossier/prise.conf"
  for session in $sessions; do
    jar="$dossier/$session"
    get "$jar" "/tickets/$ticket"
    jeton="$(champ 'transition[_token]')"
    [ -n "$jeton" ] || echec "le jeton de $session sur le ticket $ticket est introuvable."
    {
      # « next » sépare les requêtes : il en faut neuf, pas dix.
      [ ! -s "$dossier/prise.conf" ] || printf 'next\n'
      printf 'url = "%s/tickets/%s/take"\n' "$site" "$ticket"
      printf 'header = "Origin: %s"\n' "$site"
      printf 'header = "Cookie: PHPSESSID=%s"\n' "$(awk '$6 == "PHPSESSID" { print $7 }' "$jar")"
      printf 'data-urlencode = "transition[comment]="\n'
      printf 'data-urlencode = "transition[_token]=%s"\n' "$jeton"
      printf 'dump-header = "%s"\n' "$dossier/prise-$session"
      printf 'output = "/dev/null"\n'
    } >> "$dossier/prise.conf"
  done

  threads_worker "$dossier/threads-avant"
  libres="$(jq '[.[] | select(.etat == "ready")] | length' "$dossier/threads-avant")"
  [ "$libres" -ge 10 ] || echec "fils worker de FrankenPHP libres avant les prises" "attendu : au moins 10, pour que les dix requêtes soient traitées ensemble" "reçu    : $libres"

  # Les dix requêtes partent ensemble : --parallel-immediate ouvre les dix connexions sans attendre de multiplexage.
  # Le cookie de session est écrit dans l'en-tête de chaque requête, pas lu par « cookie = » : en mode parallèle, curl
  # partage son moteur de cookies entre les transferts, et une session prendrait la place d'une autre.
  curl --silent --show-error --max-time 60 --parallel --parallel-immediate --parallel-max 10 --config "$dossier/prise.conf" \
    || echec "les dix prises simultanées : curl a échoué (code $?)."
  threads_worker "$dossier/threads-apres"
  utilises="$(jq -n --slurpfile a "$dossier/threads-avant" --slurpfile b "$dossier/threads-apres" \
    '[$b[0][] as $apres | ($a[0][] | select(.i == $apres.i)) as $avant | select($apres.n > $avant.n)] | length')"

  reussites=0
  refus=0
  agent_prise=''
  for session in $sessions; do
    code="$(sed -n '1s/^HTTP\/[0-9.]* \([0-9]*\).*/\1/p' "$dossier/prise-$session")"
    destination="$(sed -n 's/^[Ll]ocation: *\([^[:cntrl:]]*\).*/\1/p' "$dossier/prise-$session" | head -n 1 | sed "s|^$site||")"
    [ "$code $destination" = "303 /tickets/$ticket" ] || echec "réponse de $session à la prise du ticket $ticket" "attendu : 303 /tickets/$ticket" "reçu    : $code $destination"
    get "$dossier/$session" "/tickets/$ticket"
    message="$(flash success)$(flash error)"

    case "$message" in
      "Le ticket est maintenant « En cours ».")
        reussites=$((reussites + 1))
        agent_prise="$session"
        ;;
      "Ce ticket est « En cours » : cette action n'est plus possible.")
        refus=$((refus + 1))
        ;;
      *)
        echec "message de $session après la prise du ticket $ticket" "attendu : la prise réussie, ou le refus « n'est plus possible »" "reçu    : $message"
        ;;
    esac
  done
  verifier "essai $essai : prises réussies sur dix" 1 "$reussites"
  verifier "essai $essai : prises refusées sur dix" 9 "$refus"
  verifier "essai $essai : lignes d'historique en base" 1 "$(sql "SELECT count(*) FROM ticket_event WHERE ticket_id = $ticket")"
  verifier "essai $essai : agent en base" "$(chloe_david "$agent_prise")" "$(sql "SELECT m.email FROM ticket t JOIN member m ON m.id = t.agent_id WHERE t.id = $ticket")"
  get "$dossier/alice" "/tickets/$ticket"
  verifier "essai $essai : lignes d'historique sur la page d'Alice" 1 "$(grep -c 'class="history-meta"' "$dossier/corps")"
  echo "OK : essai $essai : $utilises fils worker différents ont servi les dix requêtes"
  [ "$utilises" -ge 5 ] || echec "essai $essai : fils worker ayant servi les dix prises" "attendu : au moins 5 : sinon les requêtes ont été servies à la file, et l'étape ne prouve rien" "reçu    : $utilises"

  ticket_prise="$ticket_prise $ticket"
  if [ "$essai" = 1 ]; then
    premier_ticket="$ticket"
    premier_agent="$agent_prise"
  fi
  essai=$((essai + 1))
done

echo "== 3. Un email à Alice, un seul =="
attendre_email alice@example.com "$premier_ticket" 1 60
echo "OK : email d'Alice dans Mailpit (attente de $attente_email s après la fin des prises)"
relire_emails alice@example.com "$premier_ticket" 1 4
agent_email="$(chloe_david "$premier_agent")"
for autre in chloe@example.com david@example.com; do
  compter_emails "$autre" "$premier_ticket"
  verifier "emails de $autre pour le ticket $premier_ticket (l'auteur de l'action n'en reçoit pas)" 0 "$emails"
done
for ticket in $ticket_prise; do
  attendre_email alice@example.com "$ticket" 1 60
  relire_emails alice@example.com "$ticket" 1 0
done
verifier "messages restants dans la file" 0 "$(file_attente)"

# Le lien de l'email mène à la page du ticket : DEFAULT_URI est celui du conteneur.
reponse="$(curl --silent --show-error --fail --max-time 10 --get --data-urlencode "query=to:alice@example.com subject:\"Ticket n° $premier_ticket :\"" "$mailpit/api/v1/search")" || echec "Mailpit ne répond pas."
identifiant="$(printf '%s' "$reponse" | jq -er '.messages[0].ID')" || echec "email d'Alice introuvable dans Mailpit."
curl --silent --show-error --fail --max-time 10 "$mailpit/api/v1/message/$identifiant" > "$dossier/email.json" || echec "l'email n'a pas pu être lu."
lien="$(jq -r '.Text' "$dossier/email.json" | grep -o 'http[^ ]*/tickets/[0-9]*' | head -n 1)"
verifier "lien de l'email" "$site/tickets/$premier_ticket" "$lien"
get "$dossier/alice" "${lien#"$site"}"
verifier "page ouverte par le lien de l'email" 200 "$statut"
titre="$(grep -o '<h1>[^<]*</h1>' "$dossier/corps" | sed 's/<[^>]*>//g' | decoder)"
case "$titre" in
  "Contrôle prise 1 "*) echo "OK : le lien mène au ticket « $titre »" ;;
  *) echec "page du lien de l'email" "attendu : le titre du ticket $premier_ticket" "reçu    : $titre" ;;
esac
jq -e '.Text | contains("Bonjour Alice Martin")' "$dossier/email.json" > /dev/null || echec "texte de l'email" "attendu : un email adressé à Alice Martin" "reçu    : $(jq -r '.Text' "$dossier/email.json")"
echo "OK : l'email s'adresse à Alice Martin"

echo "== 4. Bob, et les jetons =="
get "$dossier/bob" "/tickets/$premier_ticket"
verifier "Bob ouvre le ticket d'Alice" 404 "$statut"
cp "$dossier/corps" "$dossier/corps-d-autrui"
get "$dossier/bob" "/tickets/$((premier_ticket + 100000))"
verifier "Bob ouvre un numéro qui n'existe pas" 404 "$statut"
cmp -s "$dossier/corps-d-autrui" "$dossier/corps" || echec "la page 404 du ticket d'Alice" "attendu : identique à celle d'un numéro inexistant" "reçu    : $(diff "$dossier/corps-d-autrui" "$dossier/corps" | head -n 5)"
echo "OK : la page 404 du ticket d'Alice est identique à celle d'un numéro inexistant (rien ne révèle qu'il existe)"
ouvrir "$dossier/bob" "Contrôle de Bob $(basename "$dossier")"
ticket_bob="$ticket"
get "$dossier/bob" "/tickets/$ticket_bob"
jeton_bob="$(champ 'transition[_token]')"
post "$dossier/bob" "/tickets/$premier_ticket/cancel" "transition[comment]=" "transition[_token]=$jeton_bob"
verifier "Bob envoie à la main une annulation du ticket d'Alice, avec son propre jeton" 404 "$statut"
verifier "le ticket d'Alice n'a pas bougé" "open" "$(sql "SELECT status FROM ticket WHERE id = $premier_ticket")"
post "$dossier/bob" "/tickets/$ticket_bob/cancel" "transition[comment]=" "transition[_token]=jeton-faux"
verifier "jeton faux : redirection" "303" "$statut"
get "$dossier/bob" "/tickets/$ticket_bob"
verifier "jeton faux : message" "Le formulaire a expiré ou n'est pas valide : rechargez la page, puis recommencez." "$(flash error)"
verifier "jeton faux : rien d'écrit" new "$(sql "SELECT status FROM ticket WHERE id = $ticket_bob")"

echo "== 5. Précision, réponse, résolution et clôture =="
alice="$dossier/alice"
agent="$dossier/$premier_agent"
agir "$agent" "$premier_ticket" ask "Quel message d'erreur voyez-vous ?" "En attente"
attendre_email alice@example.com "$premier_ticket" 2 60
agir "$alice" "$premier_ticket" answer "Le message dit : accès refusé." "En cours"
attendre_email "$agent_email" "$premier_ticket" 1 60
agir "$agent" "$premier_ticket" resolve "Accès rétabli." "Résolu"
attendre_email alice@example.com "$premier_ticket" 3 60
agir "$alice" "$premier_ticket" close "" "Clos"
attendre_email "$agent_email" "$premier_ticket" 2 60
relire_emails alice@example.com "$premier_ticket" 3 4
relire_emails "$agent_email" "$premier_ticket" 2 0
verifier "lignes d'historique du ticket $premier_ticket" 5 "$(sql "SELECT count(*) FROM ticket_event WHERE ticket_id = $premier_ticket")"
verifier "état final du ticket $premier_ticket" closed "$(sql "SELECT status FROM ticket WHERE id = $premier_ticket")"
verifier "messages restants dans la file" 0 "$(file_attente)"

echo "== 5 bis. Une clôture par la responsable : le demandeur et l'agent, deux emails exactement =="
emma="$dossier/emma"
connecter "$emma" emma@example.com
ouvrir "$alice" "Contrôle de clôture $(basename "$dossier")"
ticket_cloture="$ticket"
agir "$dossier/chloe1" "$ticket_cloture" take "" "En cours"
agir "$dossier/chloe1" "$ticket_cloture" resolve "Poste réinstallé." "Résolu"
attendre_email alice@example.com "$ticket_cloture" 2 60
relire_emails alice@example.com "$ticket_cloture" 2 4
compter_emails chloe@example.com "$ticket_cloture"
verifier "emails de Chloé avant la clôture (l'auteur de la prise et de la résolution n'en reçoit pas)" 0 "$emails"
agir "$emma" "$ticket_cloture" close "" "Clos"
attendre_email alice@example.com "$ticket_cloture" 3 60
attendre_email chloe@example.com "$ticket_cloture" 1 60
relire_emails alice@example.com "$ticket_cloture" 3 4
relire_emails chloe@example.com "$ticket_cloture" 1 0
relire_emails emma@example.com "$ticket_cloture" 0 0
emails_du_ticket "$ticket_cloture"
verifier "tous les emails du ticket $ticket_cloture, sans filtre de destinataire (2 avant la clôture + 2 de la clôture)" 4 "$emails"
verifier "messages restants dans la file" 0 "$(file_attente)"

echo "== 5 ter. Une reprise sans réponse : le demandeur est prévenu, Répondre et Reprendre ne vont jamais à la même personne =="
ouvrir "$alice" "Contrôle de reprise $(basename "$dossier")"
ticket_reprise="$ticket"
agir "$dossier/chloe1" "$ticket_reprise" take "" "En cours"
agir "$dossier/chloe1" "$ticket_reprise" ask "Quel modèle d'écran voulez-vous ?" "En attente"
attendre_email alice@example.com "$ticket_reprise" 2 60
get "$alice" "/tickets/$ticket_reprise"
grep -q "formaction=\"/tickets/$ticket_reprise/answer\"" "$dossier/corps" || echec "bouton « answer » pour le demandeur" "attendu : proposé" "reçu    : absent"
grep -q "formaction=\"/tickets/$ticket_reprise/resume\"" "$dossier/corps" && echec "bouton « resume » pour le demandeur" "attendu : jamais proposé au demandeur" "reçu    : présent"
get "$dossier/chloe1" "/tickets/$ticket_reprise"
grep -q "formaction=\"/tickets/$ticket_reprise/resume\"" "$dossier/corps" || echec "bouton « resume » pour l'agent" "attendu : proposé" "reçu    : absent"
grep -q "formaction=\"/tickets/$ticket_reprise/answer\"" "$dossier/corps" && echec "bouton « answer » pour l'agent" "attendu : jamais proposé à l'agent" "reçu    : présent"
echo "OK : « Répondre » au demandeur seul, « Reprendre sans réponse » à l'agent seul"
agir "$dossier/chloe1" "$ticket_reprise" resume "Sans réponse depuis trois jours : je reprends." "En cours"
attendre_email alice@example.com "$ticket_reprise" 3 60
relire_emails alice@example.com "$ticket_reprise" 3 4
compter_emails chloe@example.com "$ticket_reprise"
verifier "emails de Chloé pour le ticket $ticket_reprise (l'auteur de la reprise n'en reçoit pas)" 0 "$emails"
verifier "état du ticket $ticket_reprise après la reprise" open "$(sql "SELECT status FROM ticket WHERE id = $ticket_reprise")"
verifier "agent du ticket $ticket_reprise après la reprise" chloe@example.com "$(sql "SELECT m.email FROM ticket t JOIN member m ON m.id = t.agent_id WHERE t.id = $ticket_reprise")"
verifier "ligne d'historique de la reprise" resume "$(sql "SELECT transition FROM ticket_event WHERE ticket_id = $ticket_reprise ORDER BY occurred_at DESC, id DESC LIMIT 1")"
verifier "messages restants dans la file" 0 "$(file_attente)"

echo "== 6. Un refus, puis la requête suivante dans le même processus =="
dc --profile solo up -d --wait app-solo > "$dossier/demarrage" 2>&1 || { cat "$dossier/demarrage" >&2; echec "le site à un seul worker n'a pas démarré."; }
solo="$(dc port app-solo 80)" || echec "le port du site à un seul worker est introuvable."
site_solo="http://${solo/0.0.0.0/127.0.0.1}"
threads_worker "$dossier/solo-avant" app-solo
verifier "fils worker du site à un seul worker" 1 "$(jq 'length' "$dossier/solo-avant")"
# Alice ouvre le ticket sur le site principal ; Chloé le prend, puis le reprend, sur le site à un seul worker.
ouvrir "$alice" "Contrôle du refus $(basename "$dossier")"
ticket_solo="$ticket"
site_principal="$site"
site="$site_solo"
connecter "$dossier/solo-chloe" chloe@example.com
get "$dossier/solo-chloe" "/tickets/$ticket_solo"
jeton_solo="$(champ 'transition[_token]')"
post "$dossier/solo-chloe" "/tickets/$ticket_solo/take" 'transition[comment]=' "transition[_token]=$jeton_solo"
verifier "prise du ticket $ticket_solo : redirection" 303 "$statut"
post "$dossier/solo-chloe" "/tickets/$ticket_solo/take" 'transition[comment]=' "transition[_token]=$jeton_solo"
verifier "seconde prise, refusée (l'EntityManager est fermé ensuite) : redirection" 303 "$statut"
get "$dossier/solo-chloe" "/tickets/$ticket_solo"
verifier "requête suivante, même processus : GET de la page" 200 "$statut"
verifier "refus affiché" "Ce ticket est « En cours » : cette action n'est plus possible." "$(flash error)"
post "$dossier/solo-chloe" "/tickets/$ticket_solo/ask" 'transition[comment]=Une question, après le refus.' "transition[_token]=$jeton_solo"
verifier "requête suivante, même processus : POST d'une vraie action, redirection" 303 "$statut"
get "$dossier/solo-chloe" "/tickets/$ticket_solo"
verifier "requête suivante, même processus : POST d'une vraie action, message" "Le ticket est maintenant « En attente »." "$(flash success)"
verifier "lignes d'historique du ticket $ticket_solo (prise, question)" 2 "$(sql "SELECT count(*) FROM ticket_event WHERE ticket_id = $ticket_solo")"
threads_worker "$dossier/solo-apres" app-solo
# Connexion (2), page, prise, refus, page, question, page : huit requêtes, toutes par le seul worker.
verifier "requêtes servies par l'unique worker" 8 "$(jq -n --slurpfile a "$dossier/solo-avant" --slurpfile b "$dossier/solo-apres" '$b[0][0].n - $a[0][0].n')"
site="$site_principal"
dc rm -sf -v app-solo > /dev/null 2>&1 || echec "le site à un seul worker n'a pas pu être supprimé."
attendre_email alice@example.com "$ticket_solo" 2 60

echo "== 7. Worker arrêté pendant un changement d'état =="
ouvrir "$alice" "Contrôle worker arrêté $(basename "$dossier")"
ticket_worker="$ticket"
verifier "messages en file avant l'arrêt" 0 "$(file_attente)"
debut=$SECONDS
dc stop worker > "$dossier/arret-worker" 2>&1 || { cat "$dossier/arret-worker" >&2; echec "le worker ne s'arrête pas."; }
duree=$((SECONDS - debut))
verifier "arrêt propre du worker (état et code de sortie)" "exited 0" "$(docker inspect --format '{{.State.Status}} {{.State.ExitCode}}' "$(dc ps -aq worker)")"
[ "$duree" -lt 8 ] || echec "durée de l'arrêt du worker" "attendu : moins de 8 secondes (le signal d'arrêt est reçu, Docker n'a pas dû tuer le processus)" "reçu    : $duree secondes"
echo "OK : worker arrêté en $duree s"
agir "$dossier/chloe1" "$ticket_worker" take "" "En cours"
sleep 3
compter_emails alice@example.com "$ticket_worker"
verifier "emails reçus pendant que le worker est arrêté" 0 "$emails"
verifier "message en file, en attente du worker" 1 "$(file_attente)"
debut=$SECONDS
dc start worker > "$dossier/demarrage" 2>&1 || { cat "$dossier/demarrage" >&2; echec "le worker ne redémarre pas."; }
attendre_email alice@example.com "$ticket_worker" 1 60
echo "OK : email reçu $((SECONDS - debut)) s après le redémarrage du worker, sans aucune commande"
relire_emails alice@example.com "$ticket_worker" 1 4
verifier "messages restants dans la file" 0 "$(file_attente)"

echo "== 8. Mailpit arrêté pendant un changement d'état =="
ouvrir "$alice" "Contrôle Mailpit arrêté $(basename "$dossier")"
ticket_mailpit="$ticket"
dc stop mailer > "$dossier/arret-mailpit" 2>&1 || { cat "$dossier/arret-mailpit" >&2; echec "Mailpit ne s'arrête pas."; }
journal_avant="$(dc logs --no-color --no-log-prefix worker | wc -l | tr -d ' ')"
debut_arret=$SECONDS
agir "$dossier/david1" "$ticket_mailpit" take "" "En cours"
moins_de "$duree_envoi" 2 || echec "durée du changement d'état, Mailpit arrêté" "attendu : moins de 2 secondes (l'email n'est pas envoyé dans la requête)" "reçu    : $duree_envoi secondes"
echo "OK : changement d'état réussi en $duree_envoi s, Mailpit arrêté"
# Le worker essaie, échoue, et reprogramme l'envoi : seules comptent les lignes écrites depuis l'arrêt.
while ! dc logs --no-color --no-log-prefix worker | tail -n "+$((journal_avant + 1))" | grep -q 'retry'; do
  [ $((SECONDS - debut_arret)) -lt 60 ] || echec "première tentative d'envoi du worker, Mailpit arrêté" "attendu : un échec et une nouvelle tentative annoncés en moins de 60 secondes" "reçu    : aucun" "Voir : docker compose -p $projet logs worker"
  sleep 1
done
echo "OK : le worker a essayé d'envoyer l'email, a échoué, et a programmé une nouvelle tentative ($((SECONDS - debut_arret)) s)"
verifier "message gardé en file pour la nouvelle tentative" 1 "$(file_attente)"
debut=$SECONDS
dc start mailer > "$dossier/demarrage" 2>&1 || { cat "$dossier/demarrage" >&2; echec "Mailpit ne redémarre pas."; }
adresse_mailpit
# Le seul moment où Mailpit a le droit de ne pas répondre ; il perd les emails reçus avant (il les garde en mémoire).
until curl --silent --fail --max-time 5 --output /dev/null "$mailpit/api/v1/info"; do
  [ $((SECONDS - debut)) -lt 30 ] || echec "Mailpit ne répond pas 30 secondes après son redémarrage." "Voir : docker compose -p $projet logs mailer"
  sleep 1
done
echo "OK : Mailpit répond de nouveau sur $mailpit ($((SECONDS - debut)) s)"
# Nouvelles tentatives : 10 s, puis 30 s, puis 90 s après chaque échec (retry_strategy de messenger.yaml). Mailpit revient
# quelques secondes après le premier échec : l'envoi suivant réussit, environ dix secondes après lui.
attendre_email alice@example.com "$ticket_mailpit" 1 90
echo "OK : email reçu $((SECONDS - debut)) s après le retour de Mailpit, $((SECONDS - debut_arret)) s après l'arrêt, sans aucune commande"
relire_emails alice@example.com "$ticket_mailpit" 1 4
verifier "messages restants dans la file" 0 "$(file_attente)"
verifier "messages en échec définitif" 0 "$(sql "SELECT count(*) FROM messenger_messages WHERE queue_name = 'failed'")"

echo "OK : parcours complet vérifié en prod, en $(duree_depuis "$debut_script") s."
