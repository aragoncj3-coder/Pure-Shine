
FROM php:8.3-apache

# Install PHP database extensions
RUN docker-php-ext-install pdo_mysql mysqli

# Copy the entire Pure Shine project
COPY . /var/www/html/

# Set permissions
RUN chown -R www-data:www-data /var/www/html

# Railway web port
EXPOSE 8080

# Configure Apache to listen on Railway's assigned port
CMD ["sh", "-c", "PORT=${PORT:-8080}; sed -i \"s/Listen 80/Listen ${PORT}/\" /etc/apache2/ports.conf; sed -i \"s/:80>/:${PORT}>/\" /etc/apache2/sites-available/000-default.conf; apache2-foreground"]
