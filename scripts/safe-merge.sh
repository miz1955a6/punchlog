#!/usr/bin/env bash
# CI が緑であることを確かめてから squash マージする。
#
# 許可リストからは `gh pr merge` を外し、このスクリプトだけを許可する。
# 「パイプするな」「レビュー必須パスを勝手に触るな」を文章のルールではなく
# 実行経路にするのが目的 (docs/dev-process.md の 🔒 / 🔎 / 👤 を参照)。
set -euo pipefail

pr="${1:?usage: safe-merge.sh <PR番号>}"

# 人間のレビューが要るパス。ここに触れる PR は自動でマージしない。
# private リポジトリでは branch protection が使えず CODEOWNERS も効かないため、
# ここが唯一の強制点になる
PROTECTED='^(docs/adr/|database/migrations/|app/Policies/|\.github/|\.claude/|phpstan\.neon|scripts/safe-merge\.sh)'

# ① チェックが1件も登録されていない状態を「成功」と誤認しない。
#    ワークフローの構文エラーなどでジョブが作られないと、この罠にはまる
expected=5
actual=$(gh pr checks "$pr" --json name --jq 'length')
if [ "$actual" -lt "$expected" ]; then
    echo "CI のチェックが $actual 件しかありません (期待 $expected 件)。" >&2
    echo "ワークフローが動いていない可能性があります。" >&2
    exit 1
fi

# ② パイプしない。終了コードをそのまま使う
#    (パイプすると exit code が握り潰され、赤のままマージした事故が実際に起きた)
gh pr checks "$pr" --watch --fail-fast

# ③ 人間のレビューが要るパスに触れていないか
if gh pr diff "$pr" --name-only | grep -qE "$PROTECTED"; then
    echo "人間のレビューが要るパスを含みます:" >&2
    gh pr diff "$pr" --name-only | grep -E "$PROTECTED" | sed 's/^/  /' >&2
    echo "確認のうえ、手動でマージしてください。" >&2
    exit 1
fi

gh pr merge "$pr" --squash --delete-branch
