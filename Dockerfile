FROM php:8.4-apache

# Dépendances système : Poppler (pdftohtml, pdftoppm, pdfinfo, pdftotext), GD (WebP/JPEG/PNG) et Zip
RUN apt-get update && apt-get install -y --no-install-recommends \
    poppler-utils \
    libpng-dev \
    libjpeg62-turbo-dev \
    libwebp-dev \
    libfreetype6-dev \
    libzip-dev \
    unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j$(nproc) gd zip opcache \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# Activation des modules Apache
RUN a2enmod rewrite headers

# Pointer la racine Apache directement sur /var/www/html/public (isolation stricte de src/, config/, storage/)
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

# Configuration PHP dédiée
COPY config/php.ini /usr/local/etc/php/conf.d/pdf-lab.ini

# Alignement UID/GID 1000 pour correspondance transparente avec l'utilisateur hôte Linux
RUN usermod -u 1000 www-data && groupmod -g 1000 www-data

WORKDIR /var/www/html
EXPOSE 80
