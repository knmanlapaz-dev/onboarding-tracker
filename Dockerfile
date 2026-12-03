# Onboarding Tracker: PHP 8.3 + Apache. The web root is /public; src/ is not reachable from the web.
FROM php:8.3-apache

RUN a2enmod rewrite headers \
 && sed -ri 's!/var/www/html!/var/www/app/public!g' /etc/apache2/sites-available/000-default.conf /etc/apache2/apache2.conf \
 && printf 'ServerTokens Prod\nServerSignature Off\n<Directory /var/www/app/public>\n  AllowOverride All\n</Directory>\n' > /etc/apache2/conf-enabled/app.conf \
 && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
 && printf 'expose_php=Off\nmax_execution_time=300\nmemory_limit=256M\n' > "$PHP_INI_DIR/conf.d/app.ini"

WORKDIR /var/www/app
COPY src ./src
COPY public ./public

# Render (and most hosts) tell the app which port to listen on with $PORT.
ENV PORT=10000
EXPOSE 10000
CMD sed -i "s/Listen 80$/Listen ${PORT}/" /etc/apache2/ports.conf \
 && sed -i "s/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf \
 && apache2-foreground
