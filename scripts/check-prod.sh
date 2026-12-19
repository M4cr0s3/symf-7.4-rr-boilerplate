#!/bin/sh
set -eu
php -v | head -1
for p in vendor/phpunit/phpunit vendor/buggregator/trap vendor/phpstan tests .env; do
  if [ -e "/app/$p" ]; then echo "$p: PRESENT"; else echo "$p: absent"; fi
done
id
command -v rr
rr --version | head -1
