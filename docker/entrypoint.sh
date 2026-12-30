#!/bin/bash

set -e

rm -rf /var/www/html/*

cp /speedtest/*.js /speedtest/*.css /var/www/html/
cp -r /speedtest/fonts /var/www/html/fonts
cp /speedtest/index.html /var/www/html/index.html
cp /speedtest/social_meta.php /var/www/html/social_meta.php
cp /speedtest/stability.html /var/www/html/stability.html
cp -r /speedtest/images /var/www/html/images
cp /speedtest/server-list.json /var/www/html/server-list.json
cp /speedtest/favicon.ico /var/www/html/
if [ -f /speedtest/.htaccess ]; then
  cp /speedtest/.htaccess /var/www/html/.htaccess
fi

if [ "$MODE" == "standalone" ]; then
  cp -r /speedtest/backend/ /var/www/html/backend
fi

if [ "$MODE" == "backend" ]; then
  rm -rf /var/www/html/*
  cp -r /speedtest/backend/* /var/www/html/
fi

if [ "$MODE" == "frontend" ]; then
  cp /speedtest/frontend.php /var/www/html/index.php
elif [ "$MODE" == "standalone" ]; then
  cp /speedtest/standalone.php /var/www/html/index.php
fi

if [[ "$TELEMETRY" == "true" && ( "$MODE" == "frontend" || "$MODE" == "standalone" ) ]]; then
  cp /speedtest/settings.json /var/www/html/settings.json
  cp -r /speedtest/results /var/www/html/results
  cp -r /speedtest/admin /var/www/html/admin

  if [ "$MODE" == "frontend" ]; then
    mkdir -p /var/www/html/backend
    cp /speedtest/backend/getIP_util.php /speedtest/backend/traffic_limit.php /var/www/html/backend/
  fi

  mkdir -p /database/
  export SQLITE_DB_FILE="/database/db.sql"
  # The web root is recreated on every start; a new salt would break all previously shared result links
  export ID_OBFUSCATION_SALT_FILE="/database/idObfuscation_salt.php"
  chown -R www-data:www-data /database/
fi

chown -R www-data:www-data /var/www/html

if [ "$WEBPORT" != "80" ]; then
  sed -i "s/^Listen 80\$/Listen $WEBPORT/g" /etc/apache2/ports.conf
  sed -i "s/*:80>/*:$WEBPORT>/g" /etc/apache2/sites-available/000-default.conf
fi

echo "Hiz Testi / Speedtest (PHP 8.6) ready. Starting Apache..."
exec apache2-foreground
