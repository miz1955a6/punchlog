# PunchLog

中小企業向けの勤怠管理SaaS(ポートフォリオ作品)。打刻・勤怠修正の承認ワークフロー・月次締めまでを、実務水準の設計とテストで実装することを目的としています。

## コンセプト

「多機能さ」ではなく「業務アプリとしての正しさ」に焦点を当てています。

- 勤怠ドメインの複雑さ(日跨ぎ勤務・深夜労働・丸め処理・締め後の変更禁止)を正面から扱う
- 申請 → 承認の状態遷移と権限(一般社員 / 上長 / 管理者)を明確に設計する
- 監査ログにより「誰がいつ何を変更したか」を追跡可能にする

意図的にスコープ外としたもの: 有給・シフト管理、GPS打刻、給与計算(CSV連携までを責務とする)

## 技術スタック

| 領域 | 技術 |
|------|------|
| バックエンド | Laravel 13 / PHP 8.5 |
| フロントエンド | Inertia.js 3 + React 19 + TypeScript + Tailwind 4 + shadcn/ui |
| 認証 | Laravel Fortify(パスキー・2FA 対応) |
| ルーティング連携 | Laravel Wayfinder(型付き TypeScript ルート自動生成) |
| DB | PostgreSQL(開発・テストは SQLite) |
| テスト | Pest 5 |
| 静的解析 | Larastan (PHPStan) level 8 / tsc |
| フォーマッタ | Pint / Prettier / ESLint |

## 品質ゲート

すべてのコミットは以下を通過しています。

```bash
composer test      # Pint (style) + PHPStan level 8 + Pest
composer ci:check  # 上記 + ESLint + Prettier + tsc --noEmit
```

- 静的解析は level 8 を、baseline や ignore なしで維持
- 時刻計算・状態遷移などのドメインロジックはテストファーストで実装

## セットアップ

```bash
composer run setup   # install + .env 生成 + migrate + フロントビルド
composer run dev     # http://localhost:8000
```

## 設計ドキュメント

- [要件定義](docs/requirements.md) — ロール・機能要件・非機能要件・スコープ外
- [市場調査](docs/market-research.md) — 主要勤怠SaaSの機能比較・法的要件・スコープの採否判断
- [ER図](docs/er-diagram.md) — Mermaid によるスキーマ設計と設計メモ
- [状態遷移](docs/state-machines.md) — 修正申請・月次締め・打刻順序
- [デザイン方針](docs/design-guidelines.md) — shadcn/ui 準拠・状態表示規約・レスポンシブ原則
- [ADR(設計判断記録)](docs/adr/) — スタック選定、シングルテナント、打刻を一次データとする方針など

## 開発プロセス

Claude Code を実務チーム開発を模したプロセスで運用しています。Issue 駆動・PR 単位の開発、CLAUDE.md によるプロジェクト知識の共有、フック・許可リスト・laravel/pao による AI 協働の品質担保など。詳細は [CLAUDE.md](CLAUDE.md) を参照してください。
