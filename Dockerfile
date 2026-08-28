# syntax=docker/dockerfile:1

# ベースイメージはダイジェストで固定する。タグは上書きされうるため、同じコミットから
# 常に同じイメージが出るようにする (GitHub Actions を SHA で固定しているのと同じ理由)。
ARG PHP_CLI_IMAGE=serversideup/php:8.5-cli@sha256:c2cb325dda39707d3147c55010cfc76ec75cc1505972a8be871b9fa7dbb8c67b
ARG PHP_RUNTIME_IMAGE=serversideup/php:8.5-fpm-nginx@sha256:45fac19d4b9131bab3d63d346cf194cce615b026d3671fc59aed03723afaf6cb
ARG NODE_IMAGE=node:24-bookworm-slim@sha256:ba849c60be29959425b8734d57b8b4b7d56f98edd9504c9af091d5281095a71e

# ---------------------------------------------------------------------------
# ビルド: PHP 依存とフロントエンド資産
#
# Wayfinder の Vite プラグインがビルド中に `php artisan wayfinder:generate` を
# 呼んで TypeScript のルート定義を出力するため、PHP と Node を同じステージに
# 置く必要がある。Node 単体のステージでは資産をビルドできない。
# ---------------------------------------------------------------------------
FROM ${NODE_IMAGE} AS node
FROM ${PHP_CLI_IMAGE} AS build

USER root

# Debian ベース同士なので node のバイナリをそのまま持ち込める
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -sf /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm

WORKDIR /app

# 依存だけを先に入れて、アプリのコード変更でキャッシュが落ちないようにする。
# .npmrc を一緒に置くのは ignore-scripts=true を効かせるため (後から COPY . . で
# 入れても npm ci には間に合わず、ローカル・CI と異なる node_modules になる)
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader

COPY package.json package-lock.json .npmrc ./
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
FROM ${PHP_RUNTIME_IMAGE}

# OPcache は本番設定にする。validate_timestamps を既定 (1) のままにすると、
# 中身が変わらないイメージに対して include ごとに stat(2) が走り続ける
ENV PHP_OPCACHE_ENABLE=1 \
    PHP_OPCACHE_VALIDATE_TIMESTAMPS=0 \
    # 起動時に artisan optimize (設定・ルート・ビュー・イベントのキャッシュ) と
    # storage:link を走らせる。このイメージの AUTORUN_ENABLED は既定が false で、
    # false のままだと自動処理が丸ごと止まる
    AUTORUN_ENABLED=true \
    # public/ を書き込み不可にしているのでシンボリックリンクは張れない。
    # このアプリはユーザーのアップロードを扱わず storage/app/public を配信しないため不要
    AUTORUN_LARAVEL_STORAGE_LINK=false \
    # マイグレーションだけは自動実行しない。複数インスタンスが同時に起動したときに
    # 競合するため、リリースコマンドで1回だけ流す (docs/deployment.md)
    AUTORUN_LARAVEL_MIGRATION=false

WORKDIR /var/www/html

# アプリのファイルは root 所有のまま置き、実行ユーザーからは読み取り専用にする。
# 全体を www-data 所有にすると、依存の脆弱性でファイルを書ければ
# public/index.php や vendor/ を書き換えられ、永続的な RCE になる
COPY --from=build /app /var/www/html
USER root
RUN mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views \
        storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chown root:root /var/www/html

USER www-data
