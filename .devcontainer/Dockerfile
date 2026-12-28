FROM php:8.6-cli-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
        git \
        curl \
        procps \
        ca-certificates \
        libfreetype6-dev \
        libjpeg62-turbo-dev \
        libonig-dev \
        libpng-dev \
        libsqlite3-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" iconv gd mbstring pdo_sqlite \
    && rm -rf /var/lib/apt/lists/*

RUN { \
        echo "post_max_size = 128M"; \
        echo "upload_max_filesize = 128M"; \
        echo "memory_limit = 256M"; \
        echo "output_buffering = Off"; \
        echo "zlib.output_compression = Off"; \
        echo "expose_php = Off"; \
    } > /usr/local/etc/php/conf.d/speedtest.ini
