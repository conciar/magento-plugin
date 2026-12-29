#!/usr/bin/env bash
# Makes dist/ConciarMagento.zip, the file merchants install: with Composer as an artifact, or unzipped
# in app/code/Conciar/Connect. Usage: scripts/build.sh v1.2.3
# The version is written into the copy only: in the repository there is none, the tag decides.
set -euo pipefail

version="${1:?Usage: scripts/build.sh v1.2.3}"
version="${version#v}"
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Not a version: $version" >&2; exit 1; }

cd "$(dirname "$0")/.."
rm -rf dist
mkdir -p dist/module
for item in *; do
    case "$item" in dist|scripts|tests|vendor|build) ;; *) cp -R "$item" dist/module/ ;; esac
done
find dist -name .DS_Store -delete

file=dist/module/composer.json
sed -E "s/^( *)(\"name\": .*)/\1\2\n\1\"version\": \"$version\",/" "$file" > "$file.new" && mv "$file.new" "$file"
grep -qF "\"version\": \"$version\"" "$file" || { echo "Version not written to $file" >&2; exit 1; }

# Without a folder around it: Composer and Adobe's marketplace want composer.json at the top.
(cd dist/module && zip -qrX ../ConciarMagento.zip .)
rm -rf dist/module
echo "dist/ConciarMagento.zip ($version)"
