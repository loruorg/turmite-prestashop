#!/usr/bin/env bash
# Builds dist/turmite.zip, the package for the module manager of PrestaShop.
set -euo pipefail
cd "$(dirname "$0")"
mkdir -p dist
rm -f dist/turmite.zip
find turmite -type f ! -name .DS_Store | LC_ALL=C sort | zip -qX dist/turmite.zip -@
echo dist/turmite.zip
