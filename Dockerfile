# Segbin web app: PHP + Apache (same stack as XAMPP)
FROM php:8.3-apache

RUN docker-php-ext-install pdo_mysql \
 && a2enmod rewrite headers \
 && printf '<Directory /var/www/html>\n  AllowOverride All\n  Require all granted\n</Directory>\n' > /etc/apache2/conf-available/segbin.conf \
 && a2enconf segbin \
 && echo 'ServerName localhost' > /etc/apache2/conf-available/servername.conf && a2enconf servername

# Source is bind-mounted by docker-compose.yml for development; COPY keeps the image usable on its own.
COPY . /var/www/html/
