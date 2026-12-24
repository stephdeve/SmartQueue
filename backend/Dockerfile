# syntax=docker/dockerfile:1
# SmartQ — API Laravel 13 pour Render (plan gratuit, un seul service web).
#
# Apache + mod_php, worker de file, planificateur et WebSocket (Reverb) dans le même
# conteneur, lancés et surveillés par supervisord (docker/start.sh,
# docker/supervisord.conf). Tout tourne sous www-data. Aucun secret dans l'image :
# la configuration vient des variables d'environnement de Render, au démarrage.

# ─── Base : PHP 8.4, extensions, Apache, supervisord ─────────────────────────
FROM php:8.4-apache-trixie AS base

# pdo_pgsql : Supabase · gd : QR codes · intl, bcmath, zip : Laravel et exports
# pcntl : arrêt propre de queue:work, schedule:work et Reverb (signaux)
# opcache : code PHP compilé gardé en mémoire
COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
# Paquets Debian non épinglés (DL3008) : l'image de base l'est (trixie), et ses
# correctifs de sécurité doivent passer à chaque construction.
# hadolint ignore=DL3008
RUN install-php-extensions pdo_pgsql gd intl zip bcmath pcntl opcache \
    && apt-get update \
    && apt-get install -y --no-install-recommends supervisor \
    && rm -rf /var/lib/apt/lists/* /usr/local/bin/install-php-extensions

# Apache : relais WebSocket (proxy_wstunnel), modules inutiles retirés (listes de
# fichiers, page d'état), port d'écoute pris dans PORT (fourni par Render) :
# ${PORT} reste littéral, Apache le lit dans l'environnement au démarrage (SC2016).
# hadolint ignore=SC2016
RUN a2enmod rewrite headers proxy proxy_http proxy_wstunnel \
    && a2dismod -f autoindex status \
    && a2dissite 000-default \
    && sed -ri 's/^Listen .*/Listen ${PORT}/' /etc/apache2/ports.conf \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY docker/apache/smartq.conf /etc/apache2/sites-available/smartq.conf
COPY docker/apache/mpm.conf /etc/apache2/conf-available/smartq-mpm.conf
COPY docker/php/smartq.ini $PHP_INI_DIR/conf.d/zz-smartq.ini
RUN a2ensite smartq && a2enconf smartq-mpm

WORKDIR /var/www/html

# ─── Dépendances Composer : étape de construction, absente de l'image finale ──
FROM base AS vendor

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress

COPY . .
# dump-autoload lance aussi package:discover (scripts de composer.json)
RUN composer dump-autoload --optimize --no-dev --no-interaction \
    && composer check-platform-reqs --no-dev

# ─── Image finale ─────────────────────────────────────────────────────────────
FROM base

# Code en lecture seule (propriété de root) ; seuls storage/ et bootstrap/cache
# sont modifiables par www-data
COPY --from=vendor /var/www/html /var/www/html
RUN mkdir -p storage/logs storage/app/public storage/framework/cache/data \
             storage/framework/sessions storage/framework/views bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod 0755 docker/start.sh docker/with-prefix docker/supervisor-fatal \
    && ln -sfn ../storage/app/public public/storage

# Render fournit PORT (10000 par défaut). Reverb n'écoute qu'en local (8081),
# derrière Apache : un seul port exposé.
ENV PORT=10000 \
    REVERB_SERVER_PORT=8081
EXPOSE 10000

# www-data (UID 33 sous Debian), en numérique : vérifiable par la plateforme
USER 33:33
# L'image PHP/Apache arrête par SIGWINCH ; start.sh attend SIGTERM (envoyé par Render)
STOPSIGNAL SIGTERM

CMD ["/var/www/html/docker/start.sh"]
