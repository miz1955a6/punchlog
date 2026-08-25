# ADR-0001: Laravel 13 公式 React スターターキットを採用する

- Status: Accepted
- Date: 2026-08-26

## Context

転職用ポートフォリオとして、モダンで実務的な技術スタックを短期間で立ち上げたい。選択肢として (a) Laravel 12 の安定版スターターキット、(b) Laravel 13 対応の公式 React スターターキット(main ブランチ、タグ未発行)、(c) Blade / Livewire ベースの構成があった。

## Decision

(b) を採用する。Laravel 13(2026-03 リリース、破壊的変更ゼロ)+ Inertia 3 + React 19 + TypeScript を基盤とし、認証は同梱の Fortify(パスキー・2FA)、ルート連携は Wayfinder を使う。テストは PHPUnit から Pest 5 に載せ替え、静的解析はキット標準の Larastan を level 7 から 8 に引き上げる。

## Consequences

- バックエンドとモダンフロントエンドの両方を1つの作品で示せる
- スターターキットのタグ版(v1.x = Laravel 12)ではなく main ブランチ由来のため、依存更新は composer.lock で固定して追従する
- Fortify が認証コントローラを持つため、自前の認証実装は行わない(実務での「作らない判断」を明示)
