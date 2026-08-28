# syntax=docker/dockerfile:1

# ---------------------------------------------------------------------------
# ビルド: PHP 依存とフロントエンド資産
#
# Wayfinder の Vite プラグインがビルド中に `php artisan wayfinder:generate` を
# 呼んで TypeScript のルート定義を出力するため、PHP と Node を同じステージに
# 置く必要がある。Node 単体のステージでは資産をビルドできない。
# ---------------------------------------------------------------------------
FROM serversideup/php:8.5-cli AS build

USER root

# Debian ベース同士なので node のバイナリをそのまま持ち込める
COPY --from=node:24-bookworm-slim /usr/local/bin/node /usr/local/bin/node
COPY --from=node:24-bookworm-slim /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -sf /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm

WORKDIR /app

# 依存だけを先に入れて、アプリのコード変更でキャッシュが落ちないようにする
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader

COPY package.json package-lock.json ./
RUN npm ci

COPY . .

# 画面タイトルの接尾辞はビルド時に資産へ焼き込まれる (resources/js/app.tsx)。
# .env を持ち込まないビルドでは既定値の "Laravel" になってしまうため明示する
ARG VITE_APP_NAME=PunchLog
ENV VITE_APP_NAME=${VITE_APP_NAME}

RUN composer dump-autoload --optimize --no-dev --no-interaction \
    && npm run build \
    && rm -rf node_modules

# ---------------------------------------------------------------------------
# 実行: nginx + php-fpm (非 root の www-data で動く)
# ---------------------------------------------------------------------------
FROM serversideup/php:8.5-fpm-nginx

# 本番は OPcache を有効にする。マイグレーションはリリースコマンドで明示的に
# 流すため、コンテナ起動時の自動実行は使わない (docs/deployment.md)
ENV PHP_OPCACHE_ENABLE=1 \
    AUTORUN_ENABLED=false

WORKDIR /var/www/html

COPY --from=build --chown=www-data:www-data /app /var/www/html

USER www-data
