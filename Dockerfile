# Tayfun Chat - Render icin PHP + Apache
# Render PHP'yi dogrudan desteklemez; bu imaj uygulamayi Docker ile calistirir.
FROM php:8.2-apache

# Uygulama mb_substr/mb_strtolower kullaniyor; mbstring garanti olsun
RUN apt-get update \
    && apt-get install -y --no-install-recommends libonig-dev \
    && docker-php-ext-install mbstring \
    && rm -rf /var/lib/apt/lists/*

# Gerekli Apache modulleri: rewrite, headers (sw.js/manifest basliklari), mime
RUN a2enmod rewrite headers mime \
    && echo "ServerName localhost" >> /etc/apache2/apache2.conf

# .htaccess'in calismasi icin AllowOverride All (varsayilan imajda kapali)
# ve manifest mime tipi sunucu seviyesinde de tanimli olsun
RUN printf '%s\n' \
      '<Directory /var/www/html>' \
      '    AllowOverride All' \
      '    Require all granted' \
      '</Directory>' \
      'AddType application/manifest+json .json' \
      'AddType application/javascript .js' \
      > /etc/apache2/conf-available/tayfun-chat.conf \
    && a2enconf tayfun-chat

# Uygulama dosyalari (repo kokundekiler)
COPY index.php manifest.json sw.js .htaccess /var/www/html/
COPY icons/ /var/www/html/icons/

# chat-data.php ilk kayitta olusur; Apache kullanicisi (www-data)
# belge kokune yazabilmeli
RUN chown -R www-data:www-data /var/www/html \
    && chmod 755 /var/www/html /var/www/html/icons

# Render portu PORT ortam degiskeniyle verir (varsayilan 10000).
# Apache acilista o porta ayarlanir.
CMD ["sh", "-c", "sed -i \"s/^Listen .*/Listen ${PORT:-10000}/\" /etc/apache2/ports.conf && sed -i \"s/<VirtualHost \\*:[0-9]*>/<VirtualHost *:${PORT:-10000}>/\" /etc/apache2/sites-available/000-default.conf && exec apache2-foreground"]
