#!/usr/bin/env bash
#
# Lightsail のサーバー上で実行する。指定したタグのイメージに切り替える。
#
#   ./deploy.sh sha-1a2b3c4
#
# タグは CI が main の各コミットに付けたもの (Actions の Summary・GHCR で確認できる)。
# 前のタグを指定すればロールバックになるが、マイグレーションは戻らない
# (スキーマを変えたリリースの前には戻せない)。
#
# 失敗したときの状態:
#   - pull で失敗      → 何も変わらない
#   - マイグレーションで失敗 → アプリは前のバージョンのまま動く。ただし失敗した
#                         マイグレーションより前のものは適用済みで残る
#   - 切り替えで失敗    → 前のタグで作り直して戻す (マイグレーションは適用済みのまま)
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

# APP_IMAGE_TAG はこのスクリプトだけが書く行なので、素朴に読んでよい。
# 他の変数 (APP_IMAGE_REPOSITORY など) の検査は compose.yaml の ${VAR:?} に任せる
previous="$(sed -n 's/^APP_IMAGE_TAG=//p' .env)"

# シェルの環境変数は .env より優先される。成功するまで .env は書き換えない
export APP_IMAGE_TAG="$tag"

echo "==> pull ${tag}"
docker compose pull app

echo "==> pgsql を起動"
docker compose up --detach --wait pgsql

echo "==> マイグレーション"
docker compose run --rm app php artisan migrate --force

# ここで失敗すると、app はすでに新しいイメージで作り直されている
# (--wait はコンテナを作り直した後に健全性を待つ)。前のタグで作り直して戻す
echo "==> 切り替え"
if ! docker compose up --detach --wait --remove-orphans; then
    echo "切り替えに失敗しました (${tag})" >&2
    if [[ -n "$previous" ]]; then
        echo "==> ${previous} に戻します。マイグレーションは戻りません" >&2
        APP_IMAGE_TAG="$previous" docker compose up --detach --wait --remove-orphans || true
    fi
    docker compose ps >&2
    exit 1
fi

if grep -q '^APP_IMAGE_TAG=' .env; then
    sed -i.bak "s/^APP_IMAGE_TAG=.*/APP_IMAGE_TAG=${tag}/" .env
    rm -f .env.bak
else
    echo "APP_IMAGE_TAG=${tag}" >> .env
fi

# 古いイメージでディスクが埋まらないようにする。--all が無いとタグ付きの
# 旧バージョンが残り続ける。使用中のものは消えない (ロールバック時は pull し直す)。
# 対象は CI が付ける source ラベルが一致するイメージだけに絞る。絞らないと、
# このスクリプトを手元で試したときにホストの無関係なイメージまで消える (実際に消した)
source_label="$(docker inspect --format '{{ index .Config.Labels "org.opencontainers.image.source" }}' \
    "$(docker compose ps --quiet app)" 2> /dev/null || true)"
if [[ -n "$source_label" ]]; then
    docker image prune --all --force \
        --filter "label=org.opencontainers.image.source=${source_label}" > /dev/null
fi

echo "==> ${tag} をデプロイしました"
docker compose ps
