FROM php:8.2-apache

# Dipendenze di sistema per PostgreSQL PDO, cURL e fileinfo
RUN apt-get update && apt-get install -y --no-install-recommends \
    libpq-dev \
    libcurl4-openssl-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql pdo_pgsql \
    && rm -rf /var/lib/apt/lists/*

# Abilita mod_rewrite e mod_headers per sicurezza HTTP e .htaccess
RUN a2enmod rewrite headers

WORKDIR /var/www/html
COPY . /var/www/html/

# Garantisce directory uploads sicura e permessi Apache
RUN mkdir -p /var/www/html/uploads \
    && chown -R www-data:www-data /var/www/html \
    && chmod 750 /var/www/html/config /var/www/html/uploads

EXPOSE 80
