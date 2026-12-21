#!/bin/bash

# Azure starts php-fpm only when this script ENDS, while nginx already answers visitors: every
# second spent in the foreground here is a "502 Bad Gateway" for them (4 minutes on 2026-12-21).
# Keep the foreground to instant steps. Anything that boots artisan or walks a folder on /home
# (a network share) belongs in the background block of step 5.

# 1. Map the Nginx root to /public
cp /home/site/wwwroot/default.conf /etc/nginx/sites-available/default
service nginx reload

# 2. Folders the first request needs
mkdir -p /home/site/wwwroot/storage/framework/cache
mkdir -p /home/site/wwwroot/storage/framework/sessions
mkdir -p /home/site/wwwroot/storage/framework/views

# Drop what the previous release cached (config, routes, services, compiled views), so the first
# request already reads the new code. What `optimize:clear` deletes, without booting Laravel.
rm -f /home/site/wwwroot/bootstrap/cache/*.php /home/site/wwwroot/storage/framework/views/*.php

# 3. Increase PHP-FPM worker limits correctly (Fixes the 502/504 error)
sed -i 's/^pm.max_children = .*/pm.max_children = 50/g' /usr/local/etc/php-fpm.d/www.conf
sed -i 's/^pm.start_servers = .*/pm.start_servers = 10/g' /usr/local/etc/php-fpm.d/www.conf
sed -i 's/^pm.min_spare_servers = .*/pm.min_spare_servers = 5/g' /usr/local/etc/php-fpm.d/www.conf
sed -i 's/^pm.max_spare_servers = .*/pm.max_spare_servers = 15/g' /usr/local/etc/php-fpm.d/www.conf
sed -i 's/^;pm.max_requests = .*/pm.max_requests = 500/g' /usr/local/etc/php-fpm.d/www.conf

# 3b. Upload limits (fixes "413 Request Entity Too Large" on a wastage record with many photos).
# nginx's limit is client_max_body_size in default.conf. PHP's own on this image are 2 MB a file,
# 8 MB a request and 20 files a request; a wastage record sends every line's evidence photos in
# one save. Written to every directory PHP scans for ini files, before php-fpm starts.
# Keep in step with App\Support\UploadLimits.
for ini_dir in $(php -r 'echo implode(" ", array_unique(array_filter(array_merge([PHP_CONFIG_FILE_SCAN_DIR], explode(PATH_SEPARATOR, (string) getenv("PHP_INI_SCAN_DIR"))))));'); do
  if [ -d "$ini_dir" ]; then
    printf 'upload_max_filesize=20M\npost_max_size=100M\nmax_file_uploads=300\n' > "$ini_dir/zz-david-uploads.ini"
  fi
done
echo "PHP upload limits: $(php -r 'echo "file ", ini_get("upload_max_filesize"), ", request ", ini_get("post_max_size"), ", files ", ini_get("max_file_uploads");')"

# POS workers start only after this boot's migrations/configuration checks succeed.
pos_ready_file=/home/site/wwwroot/storage/framework/pos-runtime-ready
rm -f "$pos_ready_file"

# 5. Everything slow, in the background while php-fpm serves. Migrations come first, so new code
# waits for its columns as briefly as possible. The autoloader is not rebuilt here: the build
# ships it optimized.
(
  echo "🩹 Reconciling migration log (prevents 'object already exists' on imported schemas)..."
  php /home/site/wwwroot/artisan migrations:reconcile

  echo "⏳ Running migrations..."
  php /home/site/wwwroot/artisan migrate --force
  migrated=$?

  # A sales posting pause lives in the application cache, so it is put back after the clear.
  pos_was_paused=0
  if php /home/site/wwwroot/artisan sales:posting-control status 2>/dev/null | grep -q '^Sales posting paused'; then
    pos_was_paused=1
  fi
  php /home/site/wwwroot/artisan cache:clear
  if [ "$pos_was_paused" = "1" ]; then
    php /home/site/wwwroot/artisan sales:posting-control pause
  fi
  php /home/site/wwwroot/artisan queue:restart

  # Ensure the public storage symlink exists (for uploaded files like entity logos).
  # Guarded so it is harmless if the link already exists.
  if [ ! -e /home/site/wwwroot/public/storage ]; then
    php /home/site/wwwroot/artisan storage:link 2>/dev/null || true
  fi
  chmod -R 775 /home/site/wwwroot/storage /home/site/wwwroot/bootstrap/cache

  # A failed migration stops here: no config cache and no POS workers, as before.
  [ "$migrated" = "0" ] || exit 1

  echo "🔑 Syncing roles & permissions (idempotent)..."
  php /home/site/wwwroot/artisan db:seed --class=RolesAndPermissionSeeder --force

  echo "Reconciling import queue..."
  php /home/site/wwwroot/artisan imports:reconcile --apply
  
  echo "⏳ Rebuilding optimization cache..."
  php /home/site/wwwroot/artisan config:cache || exit 1
  php /home/site/wwwroot/artisan route:cache
  php /home/site/wwwroot/artisan view:cache
  # Read-only application readiness check, not a store replication command.
  # Missing BOMs are handled per receipt by the worker and do not block startup.
  if php /home/site/wwwroot/artisan pos:doctor; then
    touch "$pos_ready_file"
  else
    echo "POS sync not started: resolve pos:doctor errors and restart the app."
  fi
  echo "✅ Background tasks finished!"
) &

# 6. Reconcile import state periodically so orphaned processing rows cannot block the queue
(
  exec 8>/home/site/wwwroot/storage/framework/imports-reconciler.lock
  if ! flock -n 8; then
    echo "[$(date)] Imports reconciler is already running for this instance."
    exit 0
  fi

  until php /home/site/wwwroot/artisan migrate:status | grep "2026_06_08_000003_add_runtime_columns_to_import_logs_table" | grep -q "Ran"; do
    echo "[$(date)] Waiting for import runtime migration before starting reconciler..."
    sleep 5
  done

  while true; do
    php /home/site/wwwroot/artisan imports:reconcile --apply
    sleep 60
  done
) >> /home/site/wwwroot/storage/logs/import-reconciler.log 2>&1 &

# 7. Start queue worker for the 'imports' queue (auto-restarts if it dies)
(
  exec 9>/home/site/wwwroot/storage/framework/imports-worker.lock
  if ! flock -n 9; then
    echo "[$(date)] Imports queue worker is already running for this instance."
    exit 0
  fi

  until php /home/site/wwwroot/artisan migrate:status | grep "2026_06_08_000003_add_runtime_columns_to_import_logs_table" | grep -q "Ran"; do
    echo "[$(date)] Waiting for import runtime migration before starting queue worker..."
    sleep 5
  done

  while true; do
    echo "[$(date)] Starting queue worker..."
    php /home/site/wwwroot/artisan queue:work database \
      --queue=imports \
      --sleep=5 \
      --tries=1 \
      --timeout=3600 \
      --max-jobs=1 \
      --max-time=3500
    echo "[$(date)] Queue worker exited, restarting in 10 seconds..."
    sleep 10
  done
) >> /home/site/wwwroot/storage/logs/queue-worker.log 2>&1 &

# Dedicated POS scanner and worker. Scanner includes daily reconciliation, so
# this deployment does not depend on a separate scheduler process for POS tasks.
(
  exec 10>/home/site/wwwroot/storage/framework/pos-sales-scanner.lock
  flock -n 10 || exit 0
  until [ -f "$pos_ready_file" ]; do sleep 5; done
  while true; do
    php /home/site/wwwroot/artisan pos:scan-loop
    sleep 10
  done
) >> /home/site/wwwroot/storage/logs/pos-sales-scanner.log 2>&1 &

(
  exec 11>/home/site/wwwroot/storage/framework/pos-sales-worker.lock
  flock -n 11 || exit 0
  until [ -f "$pos_ready_file" ]; do sleep 5; done
  while true; do
    php /home/site/wwwroot/artisan queue:work database --queue=pos-sales --sleep=1 --tries=1 --timeout=3600 --max-time=3500
    sleep 2
  done
) >> /home/site/wwwroot/storage/logs/pos-sales-worker.log 2>&1 &

# Commit the orders CS missed by their commit cutoff, and email approvers the orders still waiting
# for them. Nothing runs Laravel's scheduler here, so this loop does (routes/console.php has both
# too, for a host that has one). Waits for the columns it reads.
(
  exec 12>/home/site/wwwroot/storage/framework/orders-watch.lock
  flock -n 12 || exit 0
  until php /home/site/wwwroot/artisan migrate:status | grep "2026_12_21_160000_add_auto_commit_to_orders" | grep -q "Ran"; do sleep 10; done
  while true; do
    php /home/site/wwwroot/artisan orders:auto-commit
    php /home/site/wwwroot/artisan orders:remind-approvers
    sleep 120
  done
) >> /home/site/wwwroot/storage/logs/orders-watch.log 2>&1 &

echo "🚀 Startup script finished! Handing over to php-fpm."
