FROM php:8.6-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
        libfreetype6-dev \
        libjpeg62-turbo-dev \
        libonig-dev \
        libpng-dev \
        libpq-dev \
        libsqlite3-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" iconv gd mbstring pdo_mysql pdo_pgsql pdo_sqlite \
    && a2enmod headers \
    && sed -i 's/DirectoryIndex.*/DirectoryIndex index.php index.html/' /etc/apache2/mods-enabled/dir.conf \
    && rm -rf /var/lib/apt/lists/*

RUN { \
        echo "post_max_size = 128M"; \
        echo "upload_max_filesize = 128M"; \
        echo "memory_limit = 256M"; \
        echo "output_buffering = Off"; \
        echo "zlib.output_compression = Off"; \
        echo "expose_php = Off"; \
    } > /usr/local/etc/php/conf.d/speedtest.ini

RUN mkdir -p /speedtest/

COPY backend/ /speedtest/backend/
COPY results/*.php /speedtest/results/
COPY results/*.ttf /speedtest/results/
COPY admin/ /speedtest/admin/
COPY images/ /speedtest/images/
COPY *.js *.css /speedtest/
COPY fonts/ /speedtest/fonts/
COPY index.html /speedtest/index.html
COPY social_meta.php /speedtest/social_meta.php
COPY stability.html /speedtest/stability.html
COPY settings.json /speedtest/settings.json
COPY server-list.json /speedtest/server-list.json
COPY .htaccess /speedtest/.htaccess
COPY favicon.ico /speedtest/
COPY docker/servers.json /servers.json
COPY docker/*.php /speedtest/
COPY docker/entrypoint.sh /entrypoint.sh

RUN chmod +x /entrypoint.sh

# TITLE, EMAIL, TIMEZONE, TELEMETRY_RATE_LIMIT and REDACT_IP_ADDRESSES have no default here, because a set variable
# locks the matching setting in the admin panel
ENV MODE=standalone
ENV PASSWORD=PASSWORD
ENV TELEMETRY=false
ENV ENABLE_ID_OBFUSCATION=false
ENV WEBPORT=80

VOLUME /database
EXPOSE 80
CMD ["bash", "/entrypoint.sh"]
