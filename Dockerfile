FROM php:8.3-fpm

# ⚠️ EN TÊTE, pas en fin de fichier (01/12/2026). Placé à la fin, il ne valait que pour
# le conteneur lancé : toutes les commandes du BUILD tournaient avec le APP_ENV=dev du
# .env, et `importmap:install` y plantait (MakerBundle absent, --no-dev) — en silence,
# grâce aux `|| true` retirés le même jour. Surchargeable par docker-compose/Coolify.
ARG APP_ENV=prod
ENV APP_ENV=${APP_ENV}

# Installation des dépendances système + Supervisor
RUN apt-get update && apt-get install -y \
    git unzip curl zip \
    libpq-dev libicu-dev libzip-dev libonig-dev \
    libpng-dev libjpeg-dev libfreetype6-dev \
    supervisor nginx \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install pdo pdo_pgsql intl zip opcache gd \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# Installer Composer
RUN curl -sS https://getcomposer.org/installer | php && \
    mv composer.phar /usr/local/bin/composer

# (Symfony CLI retiré le 01/12/2026 : rien ne s'en sert dans l'image, et son installeur
#  a changé de dossier d'installation — `/root/.config/symfony-cli/bin` — ce qui cassait le build.)

WORKDIR /var/www/html

COPY . .

# Création des dossiers nécessaires
RUN mkdir -p var/cache var/log public/bundles public/build public/uploads/projects public/uploads/projects/thumbnails \
    && mkdir -p /var/log/supervisor \
    && chmod -R 777 var/ public/build public/bundles public/uploads

# Installation des dépendances PHP
RUN composer install --no-dev --optimize-autoloader --no-scripts --no-interaction \
    && composer dump-autoload --optimize

# Compiler le cache de production AVANT les assets (requis pour les templates Twig)
RUN php bin/console cache:warmup --env=prod

# Build des assets (après le cache pour que les icônes soient détectées)
RUN php bin/console importmap:install
RUN php bin/console tailwind:build --minify

# Permissions finales sur var et public
RUN chmod -R 777 var/ public/
RUN chown -R www-data:www-data public/uploads

# Configuration OPcache
RUN echo "opcache.enable=1\n\
    opcache.memory_consumption=128\n\
    opcache.max_accelerated_files=10000\n\
    opcache.validate_timestamps=1\n\
    opcache.revalidate_freq=0" > /usr/local/etc/php/conf.d/opcache.ini

# Envoi de photos prises au téléphone (plusieurs Mo) — voir client_max_body_size dans docker/nginx/app.conf
RUN printf "upload_max_filesize = 25M\npost_max_size = 26M\n" > /usr/local/etc/php/conf.d/uploads.ini

# Configuration de la timezone PHP
RUN echo "date.timezone = Europe/Paris" > /usr/local/etc/php/conf.d/timezone.ini

# Copier la configuration Nginx (le vhost va écouter sur 8001)
COPY docker/nginx/app.conf /etc/nginx/sites-available/default

# Re-router les logs Nginx vers la sortie standard
RUN ln -sf /dev/stdout /var/log/nginx/access.log \
    && ln -sf /dev/stderr /var/log/nginx/error.log

# Copier la configuration Supervisor
COPY docker/supervisor/supervisord.conf /etc/supervisor/conf.d/supervisord.conf

# Copier et rendre exécutable l'entrypoint
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

EXPOSE 8001

# Utiliser l'entrypoint puis lancer Supervisor
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/conf.d/supervisord.conf"]
