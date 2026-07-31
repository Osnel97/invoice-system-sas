# Dockerfile - builds the "app" container: Apache + PHP with the extensions
# this app actually uses (mysqli for the database, gd for logo image
# compression, mbstring for the SMTP mailer's header encoding).
#
# The app CODE is not copied into this image - docker-compose.yml bind-mounts
# the whole project folder into /var/www/html instead, so editing a .php
# file on the host takes effect immediately without rebuilding the image
# (same workflow as editing files directly on the XAMPP install).
FROM php:8.2-apache

# System libraries needed to compile the PHP extensions below
RUN apt-get update && apt-get install -y --no-install-recommends \
        libonig-dev \
        libpng-dev \
        libjpeg62-turbo-dev \
        libwebp-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install mysqli gd mbstring \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# deflate = gzip compression, expires = cache headers (both used in the
# file-size/compression guidance from the deployment guide)
RUN a2enmod rewrite headers deflate expires

# Apache must honor .htaccess - the app relies on it for uploads/.htaccess
# (blocks script execution in uploaded files) and the root .htaccess
# (blocks .sql/.md/.log/.bak/.ini/.env/.yml/Dockerfile from being served)
COPY docker/apache-app.conf /etc/apache2/sites-available/000-default.conf

WORKDIR /var/www/html
