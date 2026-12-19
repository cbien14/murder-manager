#!/bin/sh
# Installation idempotente du WordPress de dev + données de test.
set -e
cd /var/www/html

echo "> Attente des fichiers WordPress..."
i=0
until [ -f wp-config.php ]; do
  i=$((i+1)); [ "$i" -gt 60 ] && { echo "wp-config.php introuvable (le conteneur wordpress tourne-t-il ?)"; exit 1; }
  sleep 2
done

if ! wp core is-installed 2>/dev/null; then
  echo "> Installation de WordPress"
  wp core install --url="${WP_URL:-http://localhost:8090}" --title="Murders — dev" \
    --admin_user=admin --admin_password=admin --admin_email=admin@localhost.test --skip-email
  wp language core install fr_FR --activate || echo "(langue fr_FR non installée, on continue)"
  wp option update timezone_string "Europe/Paris"
  wp option update date_format "j F Y"
  wp option update time_format "H:i"
  wp rewrite structure '/%postname%/' --hard
  wp plugin delete hello akismet || true
fi

if [ ! -f wp-content/plugins/murder-manager/vendor/autoload.php ]; then
  echo "> composer install (dépendances de dev du plugin)"
  composer install -d wp-content/plugins/murder-manager --no-interaction --no-progress
fi

wp plugin activate murder-manager
echo "> Données de test"
wp mm seed --reset
echo "> Prêt : ${WP_URL:-http://localhost:8090} (admin / admin)"
