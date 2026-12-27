#!/bin/bash

set -e

# Cleanup
rm -rf /var/www/html/*

# Copy frontend & core files
cp /speedtest/*.js /var/www/html/
cp /speedtest/index.html /var/www/html/index.html
cp /speedtest/favicon.ico /var/www/html/
if [ -f /speedtest/.htaccess ]; then
  cp /speedtest/.htaccess /var/www/html/.htaccess
fi

# Set up backend side for standalone mode
if [ "$MODE" == "standalone" ]; then
  cp -r /speedtest/backend/ /var/www/html/backend
fi

if [ "$MODE" == "backend" ]; then
  rm -f /var/www/html/index.html
  cp -r /speedtest/backend/* /var/www/html/
fi

# Set up index.php for frontend-only or standalone modes
if [ "$MODE" == "frontend" ]; then
  cp /speedtest/frontend.php /var/www/html/index.php
  sed -i 's/DirectoryIndex index.html index.php/DirectoryIndex index.php index.html/g' /var/www/html/.htaccess 2>/dev/null || true
elif [ "$MODE" == "standalone" ]; then
  cp /speedtest/standalone.php /var/www/html/index.php
  sed -i 's/DirectoryIndex index.html index.php/DirectoryIndex index.php index.html/g' /var/www/html/.htaccess 2>/dev/null || true
fi

# Apply Telemetry settings when running in standalone or frontend mode and telemetry is enabled
if [[ "$TELEMETRY" == "true" && ( "$MODE" == "frontend" || "$MODE" == "standalone" ) ]]; then
  cp -r /speedtest/results /var/www/html/results

  if [ "$MODE" == "frontend" ]; then
    mkdir -p /var/www/html/backend
    cp /speedtest/backend/getIP_util.php /var/www/html/backend/
  fi

  mkdir -p /database/
  export SQLITE_DB_FILE="/database/db.sql"
  chown -R www-data:www-data /database/
fi

chown -R www-data:www-data /var/www/html

# Allow selection of Apache port for network_mode: host
if [ "$WEBPORT" != "80" ]; then
  sed -i "s/^Listen 80\$/Listen $WEBPORT/g" /etc/apache2/ports.conf
  sed -i "s/*:80>/*:$WEBPORT>/g" /etc/apache2/sites-available/000-default.conf
fi

echo "Hız Testi / Speedtest (PHP 8.6) hazır. Apache başlatılıyor..."
exec apache2-foreground
