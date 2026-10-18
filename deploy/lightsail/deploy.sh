#!/usr/bin/env bash
#
# Lightsail のサーバー上で実行する。指定したタグのイメージに切り替える。
#
#   ./deploy.sh sha-1a2b3c4
#
# タグは CI が main の各コミットに付けたもの (GHCR で確認できる)。CI が緑の
# コミットだけを指定すること。前のタグを指定すればロールバックになるが、
# マイグレーションは戻らない (スキーマを変えたリリースの前には戻せない)。
#
# 手順はデプロイ手順書と同じ: マイグレーションは起動時ではなく明示的に1回流す。

set -euo pipefail

cd "$(dirname "$0")"

tag="${1:-}"
if [[ -z "$tag" ]]; then
    echo "使い方: ./deploy.sh <イメージのタグ (例: sha-1a2b3c4)>" >&2
    exit 2
fi
# .env に書き込むので、sed の区切りや改行を含む値を通さない
if [[ ! "$tag" =~ ^[A-Za-z0-9_][A-Za-z0-9_.-]*$ ]]; then
    echo "タグに使えない文字が含まれています: $tag" >&2
    exit 2
fi
if [[ ! -f .env ]]; then
    echo ".env がありません。.env.example を元に作成してください" >&2
    exit 1
fi

repository="$(sed -n 's/^APP_IMAGE_REPOSITORY=//p' .env)"
if [[ -z "$repository" ]]; then
    echo ".env に APP_IMAGE_REPOSITORY がありません" >&2
    exit 1
fi

# シェルの環境変数は .env より優先される。成功するまで .env は書き換えず、
# 途中で失敗したら .env は前のタグのまま残る (次の docker compose up で戻る)
export APP_IMAGE_TAG="$tag"

echo "==> pull ${repository}:${tag}"
docker compose pull app

echo "==> pgsql を起動"
docker compose up --detach --wait pgsql

echo "==> マイグレーション"
docker compose run --rm app php artisan migrate --force

echo "==> 切り替え"
docker compose up --detach --wait --remove-orphans

if grep -q '^APP_IMAGE_TAG=' .env; then
    sed -i.bak "s/^APP_IMAGE_TAG=.*/APP_IMAGE_TAG=${tag}/" .env
    rm -f .env.bak
else
    echo "APP_IMAGE_TAG=${tag}" >> .env
fi

# 古いイメージでディスクが埋まらないようにする (使用中のものは消えない)
docker image prune --force > /dev/null

echo "==> ${tag} をデプロイしました"
docker compose ps
