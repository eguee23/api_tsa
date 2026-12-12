FROM php:7.4-apache

# php:7.4 usa Debian bullseye (sin soporte): no se instalan paquetes con apt.
# git no es necesario: vendor/ se monta desde el host.
RUN curl -L -C - --progress-bar -o /usr/local/bin/composer https://getcomposer.org/composer.phar
RUN chmod 755 /usr/local/bin/composer
RUN docker-php-ext-install pdo_mysql mysqli
# xdebug 3.1.x es la última versión compatible con PHP 7.4 (la config xdebug.mode es de xdebug 3)
RUN pecl install xdebug-3.1.6
RUN docker-php-ext-enable xdebug
RUN echo "xdebug.mode=debug" | tee -a /usr/local/etc/php/conf.d/xdebug.ini \
    && echo "xdebug.client_port=9003" | tee -a /usr/local/etc/php/conf.d/xdebug.ini \
    && echo "xdebug.start_with_request=yes" | tee -a /usr/local/etc/php/conf.d/xdebug.ini \
    && echo "xdebug.discover_client_host=true" | tee -a /usr/local/etc/php/conf.d/xdebug.ini \
    && echo "xdebug.client_host=host.docker.internal" | tee -a /usr/local/etc/php/conf.d/xdebug.ini
RUN a2enmod rewrite