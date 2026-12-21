#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
slug=payneteasy-payment-gateway
version=$(awk '/^ \* Version:/ {print $3}' "$slug/$slug.php")
stable=$(awk '/^Stable tag:/ {print $3}' "$slug/readme.txt")
[[ "$version" =~ ^2\.[0-9]+\.[0-9]+$ && "$version" == "$stable" ]]
[[ -z "${TAG:-}" || "$TAG" == "v$version" ]]
files=(
  "$slug/$slug.php" "$slug/Payneteasy.lib.php" "$slug/index.php"
  "$slug/readme.txt" "$slug/LICENSE.txt"
  "$slug"/WC_Payneteasy/{Checkout,LogViewer,Query,Redirect,index}.php
  "$slug"/assets/css/{admin_order,admin_settings,checkout,LogViewer}.css
  "$slug"/assets/js/{admin_order,admin_settings,blocks,challenge,checkout,LogViewer}.js
  "$slug/assets/img/payneteasy.png"
)
for file in "${files[@]}"; do
  [[ -f "$file" && ! -L "$file" ]] || { echo "Invalid file: $file" >&2; exit 1; }
  if [[ "$file" = *.php ]]; then php -l "$file"; fi
done
mkdir -p dist
tmp=$(mktemp -d dist/build.XXXXXXXX)
zip -Xq "$tmp/$slug.zip" "${files[@]}"
unzip -tq "$tmp/$slug.zip"
mv "$tmp/$slug.zip" "dist/$slug.zip"
rmdir "$tmp"
echo "Built dist/$slug.zip ($version)"
