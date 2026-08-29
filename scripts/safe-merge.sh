#!/usr/bin/env bash
#
# CI が緑であることを確かめてから squash マージする。
#
# **これは事故を防ぐガードレールであって、セキュリティ境界ではない。**
# エージェントはこのスクリプト自体を書き換えられるし、ユーザレベルの許可設定に
# `git push *` `git merge *` `git checkout *` があるため、ローカルでマージして
# push する経路も残っている。private リポジトリでは branch protection が
# 使えない (gh api が 403) ため、**本当の強制点は人間のレビューだけ**。
# ここで防げるのは「うっかり」であって「その気になった場合」ではない。
#
# 防ぐもの:
#   - CI の結果を確かめずにマージする (実装6で実際に起きた)
#   - チェックが未登録の状態を「成功」と誤認する
#   - 設計判断・ゲート定義に触れる変更を、人間を通さずにマージする
set -euo pipefail

pr="${1:?usage: safe-merge.sh <PR番号>}"

# 引数は PR 番号だけを受け付ける。URL やブランチ名を渡せると、
# 保護パスの一覧が意味を持たない別リポジトリに対して全工程が走る
if ! [[ "$pr" =~ ^[0-9]+$ ]]; then
    echo "PR 番号 (数字) を渡してください: $pr" >&2
    exit 1
fi

repo="miz1955a6/punchlog"

# 人間のレビューが要るパス。設計判断と、ゲートを定義するファイル。
# ゲート定義を含めるのは、テストの中身を空にしてもジョブ数は変わらないため
PROTECTED='^(docs/adr/|database/migrations/|app/Policies/|\.github/|\.claude/|phpstan\.neon|pint\.json|phpunit\.xml|composer\.json|package\.json|vitest\.config\.ts|eslint\.config\.js|scripts/safe-merge\.sh)'

# CI が緑であることの条件。名前で確かめる。
# 本数だけを見ると、ワークフローが壊れて別のチェックが入っていても通ってしまう
REQUIRED=(
    "CI (SQLite)"
    "Tests (PostgreSQL)"
    "Dependency audit"
    "Mutation testing"
    "Docker image"
)

# ① 保護パスの判定を最初に行う。
#    後ろに置くと、拒否される PR でもミューテーションジョブの完走 (15分) を待つ
#
#    パイプで grep -q に渡すと、grep が先に終了して SIGPIPE が起き、
#    pipefail によりパイプライン全体が非0になる → if が偽 → **保護をすり抜ける**。
#    実際に再現した (status 141)。必ず変数に受けてから判定する。
#
#    リネームは gh pr diff --name-only では変更後のパスしか出ないため、
#    保護ディレクトリの外へ動かす変更を見逃す。API から previous_filename も取る
changed=$(gh api "repos/${repo}/pulls/${pr}/files" --paginate \
    --jq '.[] | .filename, (.previous_filename // empty)')

# 大文字小文字を区別しない (GitHub 側は区別するので docs/ADR/ で回避できてしまう)
if printf '%s\n' "$changed" | grep -qiE "$PROTECTED"; then
    echo "人間のレビューが要るパスを含みます:" >&2
    printf '%s\n' "$changed" | grep -iE "$PROTECTED" | sed 's/^/  /' >&2
    echo "内容を確認のうえ、手動でマージしてください。" >&2
    exit 1
fi

# ② 必要なチェックが揃っていることを名前で確かめる
checks=$(gh pr checks "$pr" --repo "$repo" --json name,state)
missing=()
for name in "${REQUIRED[@]}"; do
    printf '%s' "$checks" | grep -qF "\"name\":\"${name}\"" || missing+=("$name")
done

if [ ${#missing[@]} -gt 0 ]; then
    echo "必要なチェックが登録されていません: ${missing[*]}" >&2
    echo "ワークフローが動いていない可能性があります。" >&2
    exit 1
fi

# ③ パイプしない。終了コードをそのまま使う
#    (パイプすると exit code が握り潰され、赤のままマージした事故が実際に起きた)
gh pr checks "$pr" --repo "$repo" --watch --fail-fast

# ④ 検証したコミットだけをマージする。
#    --watch の完了からマージまでの間に push が入ると、見ていないコミットが入る
head=$(gh pr view "$pr" --repo "$repo" --json headRefOid --jq '.headRefOid')

gh pr merge "$pr" --repo "$repo" --squash --match-head-commit "$head"

# ブランチ削除の失敗でマージ自体を失敗扱いにしない (再実行されると紛らわしい)
gh api --method DELETE "repos/${repo}/git/refs/heads/$(gh pr view "$pr" --repo "$repo" --json headRefName --jq '.headRefName')" >/dev/null 2>&1 \
    || echo "ブランチの削除に失敗しました (マージは完了しています)" >&2
