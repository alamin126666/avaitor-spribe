# AVAAITOR - Render deployment (Apache + PHP)
FROM php:8.2-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
    libzip-dev \
    && docker-php-ext-install pdo_mysql \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

ENV APACHE_DOCUMENT_ROOT=/var/www/html
WORKDIR /var/www/html

COPY . /var/www/html/

# Render routes traffic to the container's assigned port.
# Apache listens on 10000, which is Render's default web-service port.
RUN sed -i 's/Listen 80/Listen 10000/' /etc/apache2/ports.conf \
    && sed -i 's/:80>/:10000>/' /etc/apache2/sites-available/000-default.conf \
    && chown -R www-data:www-data /var/www/html/backend/storage \
    && chmod -R 775 /var/www/html/backend/storage

EXPOSE 10000
