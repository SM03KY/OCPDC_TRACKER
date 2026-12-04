FROM php:8.2-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libzip-dev curl \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql zip \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

RUN { \
        echo "display_errors=Off"; \
        echo "log_errors=On"; \
        echo "upload_max_filesize=16M"; \
        echo "post_max_size=16M"; \
        echo "memory_limit=256M"; \
        echo "max_execution_time=60"; \
        echo "expose_php=Off"; \
    } > /usr/local/etc/php/conf.d/aip.ini

WORKDIR /var/www/html

COPY . /var/www/html

RUN chown -R www-data:www-data /var/www/html

EXPOSE 80
