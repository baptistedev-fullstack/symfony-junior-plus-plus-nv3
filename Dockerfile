# ATTENTION : image de formation (dev), pas une image de production.
# Elle contient les dépendances de développement (PHPUnit, PHPStan, les fixtures, pcov), les valeurs de .env et de .env.dev
# (dont l'APP_SECRET de développement, public) et les tests. Le même contenu sert au site (app) et à l'envoi des emails
# (worker) : voir compose.yaml. tests/verifier-tickets.sh la lance en prod (APP_ENV=prod, APP_DEBUG=0, mode worker de
# FrankenPHP) avec un APP_SECRET tiré au hasard. L'image de production multi-étapes vient à un niveau suivant.
#
# En prod, docker/entrypoint.sh refuse de démarrer si APP_SECRET manque ou vaut la valeur de dev du dépôt, puis chauffe le
# cache : un conteneur de prod qui ne compile pas s'arrête tout de suite.
# Base épinglée par digest (l'index multi-architecture) : une étiquette peut être repoussée, et l'image publiée par
# le job publish serait alors construite sur une autre base que celle des contrôles. L'étiquette correspondante :
# dunglas/frankenphp:1.14.3-php8.5.14-trixie
FROM dunglas/frankenphp@sha256:844173728f930a0d5ce86a2b75255b32966b57842f2a302c63fa2c13db687ffb

LABEL org.opencontainers.image.description="Image de formation (dev), pas une image de production" \
      org.opencontainers.image.licenses="MIT"

# intl : dates en français. zip : installation des paquets par Composer. pdo_pgsql : pilote PostgreSQL.
# pcntl : sans elle, le worker ne reçoit pas le signal d'arrêt, et Docker le tue au bout de 10 secondes.
# pcov : mesure de la couverture des tests.
RUN install-php-extensions @composer intl zip pdo_pgsql pcntl pcov

# En-têtes du noyau, venus de l'image de base : Debian en a corrigé les failles après sa construction. À retirer quand une
# base plus récente les contient.
RUN apt-get update \
    && apt-get install --yes --no-install-recommends --only-upgrade linux-libc-dev \
    && rm -rf /var/lib/apt/lists/*

# Un utilisateur sans privilège, selon la documentation de FrankenPHP (« Running as a Non-Root User ») : le droit
# d'écouter sur le port 80 donné au binaire, l'écriture dans les dossiers de Caddy et dans /app (COPY --chown ne
# change pas le propriétaire du dossier lui-même).
ARG USER=app
RUN useradd --create-home "$USER" \
    && setcap CAP_NET_BIND_SERVICE=+eip /usr/local/bin/frankenphp \
    && chown -R "$USER:$USER" /config/caddy /data/caddy \
    && install -d -o "$USER" -g "$USER" /app

# HTTP simple sur le port 80, pour n'importe quel nom de domaine : l'image est jointe directement, sans proxy.
ENV SERVER_NAME=:80

WORKDIR /app

COPY --chown=$USER:$USER . /app

USER $USER

RUN composer install --no-interaction --prefer-dist

# Avant le serveur : le secret de prod contrôlé, le cache chauffé, puis l'entrée d'origine de l'image.
ENTRYPOINT ["/app/docker/entrypoint.sh"]
CMD ["--config", "/etc/frankenphp/Caddyfile", "--adapter", "caddyfile"]
