FROM php:8.3-apache

# libreoffice-writer/-calc/-impress cover doc(x)/xls(x)/ppt(x) without the
# full suite; unzip is needed by composer to extract dist packages
RUN apt-get update && apt-get install -y --no-install-recommends \
        libreoffice-writer \
        libreoffice-calc \
        libreoffice-impress \
        fontconfig \
        unzip \
    && rm -rf /var/lib/apt/lists/*

# ar-php requires ext-calendar (bundled on Windows PHP, not in this image)
RUN docker-php-ext-install calendar

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Serve from public/ and allow the .htaccess front-controller rewrite
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' \
        /etc/apache2/sites-available/*.conf /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
    && a2enmod rewrite

RUN { \
        echo 'upload_max_filesize=64M'; \
        echo 'post_max_size=64M'; \
        echo 'max_execution_time=180'; \
        echo 'memory_limit=512M'; \
    } > /usr/local/etc/php/conf.d/watermark.ini

WORKDIR /var/www/html

COPY composer.json composer.lock* ./
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-progress --no-autoloader

COPY . .
RUN composer dump-autoload --optimize --no-dev

# LibreOffice needs a writable HOME; tFPDF writes font metric caches into
# fonts/unifont at first use
ENV HOME=/tmp
RUN chown -R www-data:www-data storage fonts/unifont

HEALTHCHECK --interval=30s --timeout=5s --start-period=15s \
    CMD curl -fs http://localhost/v1/health || exit 1

EXPOSE 80
