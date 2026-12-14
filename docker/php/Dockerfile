# Kobra's local development image (compose.yaml): PHP 8.5 with Apache, which reads www/.htaccess the way
# the hosting does. Only the PHP runtime lives here: the project is mounted at /var/www/html.
FROM php:8.5-apache

# Extensions beyond the official image's defaults:
#   gd        uploads and WebP thumbnails (JPEG, PNG, GIF, WebP)
#   exif      photo orientation in thumbnails (Thumbnailer)
#   intl      Strings::webalize() for page links and upload file names
#   pdo_mysql Doctrine and Nette Database
# git and unzip let Composer install packages.
RUN apt-get update \
	&& apt-get install -y --no-install-recommends libjpeg62-turbo-dev libpng-dev libwebp-dev libicu-dev git unzip \
	&& docker-php-ext-configure gd --with-jpeg --with-webp \
	&& docker-php-ext-install -j"$(nproc)" gd exif intl pdo_mysql \
	&& rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

# PHP's development defaults (errors shown, E_ALL); Kobra's own settings come from docker/php/dev.ini.
RUN cp "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"

# Modules www/.htaccess relies on (mod_deflate is on by default), and the document root www/.
RUN a2enmod rewrite expires \
	&& echo 'ServerName localhost' > /etc/apache2/conf-available/servername.conf \
	&& a2enconf servername
COPY vhost.conf /etc/apache2/sites-available/000-default.conf
