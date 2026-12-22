# SmartQ — API Laravel 13 pour Render (plan gratuit, un seul service web).
# Apache + mod_php, Reverb (WebSocket), queue:work et schedule:work dans le même
# conteneur : voir docker/start.sh.
FROM php:8.4-apache

# ─── Extensions PHP ───────────────────────────────────────────────────────────
# pdo_pgsql : Supabase · gd : QR codes · pcntl : signaux de queue:work / Reverb
COPY --from=mlocati/php-extension-installer:latest /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_pgsql gd intl zip bcmath pcntl opcache

# ─── Apache ───────────────────────────────────────────────────────────────────
RUN a2enmod rewrite headers proxy proxy_http proxy_wstunnel \
    && a2dissite 000-default \
    && sed -ri 's/^Listen .*/Listen ${PORT}/' /etc/apache2/ports.conf \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

# ─── Dépendances Composer (couche mise en cache) ──────────────────────────────
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress

# ─── Configuration Apache / PHP ───────────────────────────────────────────────
COPY docker/apache/smartq.conf /etc/apache2/sites-available/smartq.conf
COPY docker/apache/mpm.conf /etc/apache2/conf-available/smartq-mpm.conf
COPY docker/php/smartq.ini $PHP_INI_DIR/conf.d/zz-smartq.ini
RUN a2ensite smartq && a2enconf smartq-mpm

# ─── Code applicatif ──────────────────────────────────────────────────────────
COPY . .
RUN composer dump-autoload --optimize --no-dev --no-interaction \
    && mkdir -p storage/logs storage/app/public storage/framework/cache/data \
                storage/framework/sessions storage/framework/views bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod +x docker/start.sh

# Render fournit PORT (10000 par défaut) ; Reverb reste en local
ENV PORT=10000 \
    REVERB_SERVER_PORT=8081
EXPOSE 10000

CMD ["/var/www/html/docker/start.sh"]
