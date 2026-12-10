# Stage 1: install PHP libraries (PHPMailer) with Composer.
# Versions are pinned in composer.lock. Only the finished vendor/ folder is copied below.
FROM composer:2.11 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --classmap-authoritative

# Stage 2: the website.
FROM php:8.2-apache
# gd and exif: clean images sent in messages (removes EXIF/GPS data, keeps the photo upright).
# exiftool and qpdf: remove the metadata (author name, software, dates) from report PDFs
# (backend/pdf_clean.php); qpdf rewrites the file so the removed metadata cannot be recovered.
RUN apt-get update     && apt-get install -y --no-install-recommends libjpeg62-turbo-dev libpng-dev libwebp-dev libimage-exiftool-perl qpdf     && docker-php-ext-configure gd --with-jpeg --with-webp     && docker-php-ext-install -j"$(nproc)" mysqli pdo_mysql gd exif     && rm -rf /var/lib/apt/lists/*

# PHP libraries live in /var/www/vendor, outside the web root (/var/www/html = docs/).
COPY --from=vendor /app/vendor /var/www/vendor

# Hardened PHP settings
RUN { \
      echo 'upload_max_filesize = 6M'; \
      echo 'post_max_size = 8M'; \
      echo 'display_errors = Off'; \
      echo 'log_errors = On'; \
      echo 'session.cookie_httponly = 1'; \
      echo 'session.cookie_samesite = Lax'; \
      echo 'session.use_strict_mode = 1'; \
      echo 'expose_php = Off'; \
      echo 'auto_prepend_file = /var/www/html/backend/bootstrap.php'; \
    } > /usr/local/etc/php/conf.d/dissent.ini

# Apache: hide the version, refuse backups/config files and the PHP helper folders.
# "zz-" makes it load after Debian's security.conf, which would otherwise win.
COPY dissent-apache.conf /etc/apache2/conf-available/zz-dissent.conf
RUN a2enconf zz-dissent

