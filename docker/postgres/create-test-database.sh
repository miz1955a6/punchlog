#!/bin/bash
# テスト用データベースを初期化時に作る。開発用の DB を RefreshDatabase で
# 消してしまわないよう、テストは punchlog_test を使う (docs/deployment.md)。
set -e

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" <<-EOSQL
    CREATE DATABASE "${POSTGRES_DB}_test" OWNER "$POSTGRES_USER";
EOSQL
