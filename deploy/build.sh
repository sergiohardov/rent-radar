#!/usr/bin/env bash
#
# Packs what production needs from laravel/. Run after `composer install --no-dev`.
# The list names what goes in, so a new development file does not get there by accident.
#
#   deploy/build.sh rent-radar.tar.gz

set -euo pipefail

target=$(realpath "$1")
cd "$(dirname "${BASH_SOURCE[0]}")/../laravel"

# The caches of this machine and its logs stay here
tar -czf "$target" \
    --exclude='bootstrap/cache/*.php' \
    --exclude='storage/logs/*.log' \
    --exclude='storage/framework/views/*.php' \
    --exclude='public/storage' \
    --exclude='public/hot' \
    app artisan bootstrap composer.json composer.lock config database lang \
    public resources routes storage vendor
