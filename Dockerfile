FROM php:8.3-apache

# mod_deflate skulle buffra/komprimera MJPEG-strömmen – stäng av den
RUN a2dismod -f deflate \
 && sed -ri 's!/var/www/html!/var/www/app/public!g' \
      /etc/apache2/sites-available/000-default.conf /etc/apache2/apache2.conf \
 && echo 'ServerName camview' > /etc/apache2/conf-enabled/servername.conf \
 && echo 'ServerTokens Prod' >> /etc/apache2/conf-enabled/servername.conf \
 && echo 'ServerSignature Off' >> /etc/apache2/conf-enabled/servername.conf

COPY docker/php.ini /usr/local/etc/php/conf.d/camview.ini
COPY app/ /var/www/app/

ENV CAMVIEW_CONFIG=/config/cameras.ini
EXPOSE 80

# Traefik skickar ingen trafik till en container förrän den är "healthy" –
# kort intervall så att den blir det inom ett par sekunder efter start
HEALTHCHECK --interval=10s --timeout=5s --start-period=5s --retries=3 \
  CMD php -r 'exit(@file_get_contents("http://127.0.0.1/manifest.php") === false ? 1 : 0);'
