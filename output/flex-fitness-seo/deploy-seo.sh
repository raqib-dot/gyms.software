#!/usr/bin/env bash
set -euo pipefail
app_root=/home/manflexfitness/webapps/gym-node-man-flexfitness
stage="$app_root/storage/app/private/flex-seo-20260921-01a0c5a6"
layout="$app_root/resources/views/tenant/templates/layout.blade.php"
expected=664f16a48185d41c49250062358625f333ea7ec3a5f063e5fe97d18c46be0563
actual=$(sha256sum "$layout" | cut -d ' ' -f 1)
if [ "$actual" != "$expected" ]; then
    echo 'Live layout changed since inspection; refusing to overwrite it.' >&2
    exit 1
fi
test ! -e "$stage/layout-before.blade.php"
cp -p "$layout" "$stage/layout-before.blade.php"
php -l "$stage/apply-tenant-seo.php"
sudo -u manflexfitness mkdir -p "$app_root/storage/app/public/website/1/seo"
install -m 644 -o manflexfitness -g manflexfitness "$stage/flex-fitness-birmingham-og-20260921.jpg" "$app_root/storage/app/public/website/1/seo/flex-fitness-birmingham-og-20260921.jpg"
sudo -u manflexfitness php "$stage/apply-tenant-seo.php"
install -m 644 -o manflexfitness -g manflexfitness "$stage/layout.blade.php" "$layout.seo-new"
mv "$layout.seo-new" "$layout"
echo 'Flex Fitness SEO settings, image and template connection applied.'
