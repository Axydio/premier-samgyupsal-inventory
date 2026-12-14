
# Premier Samgyupsal - PHP 8.3 + Apache + PostgreSQL
FROM php:8.3-apache

# Install PostgreSQL and multibyte string extensions.
RUN apt-get update \
 && apt-get install -y --no-install-recommends libpq-dev libonig-dev \
 && docker-php-ext-install pdo_pgsql mbstring \
 && rm -rf /var/lib/apt/lists/* \
 && a2enmod rewrite headers \
 && a2dissite 000-default \
 && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

# PHP production configuration.
COPY docker/php.ini $PHP_INI_DIR/conf.d/zz-premier.ini

# Apache virtual host.
COPY docker/vhost.conf /etc/apache2/sites-available/premier.conf

# Use 8080 as the build-time default.
# The entrypoint adjusts it to Railway's assigned PORT at startup.
RUN a2ensite premier \
 && sed -i 's/^Listen 80$/Listen 8080/' /etc/apache2/ports.conf \
 && printf 'ServerName localhost\nServerTokens Prod\nServerSignature Off\n' > /etc/apache2/conf-available/premier.conf \
 && a2enconf premier

WORKDIR /var/www/html

COPY . /var/www/html

RUN chmod +x docker/entrypoint.sh \
 && chown -R www-data:www-data /var/www/html

ENV PORT=8080
EXPOSE 8080

# Run migrations before starting Apache.
ENTRYPOINT ["/var/www/html/docker/entrypoint.sh"]
