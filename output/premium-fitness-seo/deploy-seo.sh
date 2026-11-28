#!/usr/bin/env bash
set -euo pipefail
app_root=/home/uklondon1/webapps/gym-node-uk-london-1
stage="$app_root/storage/app/private/premium-seo-20260922-01a0c63e"
destination="$app_root/storage/app/public/website/2/seo/premium-fitness-birmingham-og-20260922.jpg"
test ! -e "$destination"
test ! -e "$stage/seo-before.json"
test -L "$app_root/public/storage"
php -l "$stage/apply-tenant-seo.php"
sudo -u uklondon1 mkdir -p "$(dirname "$destination")"
install -m 644 -o uklondon1 -g uklondon1 "$stage/premium-fitness-birmingham-og-20260922.jpg" "$destination"
sudo -u uklondon1 php "$stage/apply-tenant-seo.php"
