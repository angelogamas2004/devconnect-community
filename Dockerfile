FROM php:8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates \
    && docker-php-ext-install pdo_mysql \
    && a2enmod headers rewrite \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html
COPY . /var/www/html
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-devconnect.ini

EXPOSE 80

CMD ["sh", "-c", "mkdir -p /tmp/apache2/run /tmp/apache2/lock && ln -sf /proc/self/fd/1 /tmp/apache2/access.log && ln -sf /proc/self/fd/2 /tmp/apache2/error.log && export APACHE_RUN_USER=www-data APACHE_RUN_GROUP=www-data APACHE_RUN_DIR=/tmp/apache2/run APACHE_PID_FILE=/tmp/apache2/run/apache2.pid APACHE_LOCK_DIR=/tmp/apache2/lock APACHE_LOG_DIR=/tmp/apache2 && exec apache2 -D FOREGROUND"]
