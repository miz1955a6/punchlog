# PunchLog

中小企業向け勤怠管理SaaS。転職用ポートフォリオとして、実務水準の設計・テスト・運用プロセスを示すことを目的とする。

## 技術スタック

- Laravel 13 / PHP 8.5(要件は 8.3+)
- Inertia.js 3 + React 19 + TypeScript + Tailwind 4 + shadcn/ui (`resources/js/`)
- 認証: Laravel Fortify(パスキー・2FA対応)
- Wayfinder: ルートを型付き TypeScript 関数として自動生成(`resources/js/routes/` は自動生成物、手で編集しない)
- Pest 5 (テスト) / Larastan (PHPStan) level 8 (静的解析) / Pint + Prettier + ESLint (整形)
- laravel/pao: AIエージェント実行時はテスト・解析出力が圧縮JSONになる(正常動作)
- DB: 開発・テストは SQLite、本番想定は PostgreSQL

## コマンド

```bash
composer test           # 品質ゲート一括: Pint チェック + PHPStan + Pest(コミット前に必ず通す)
composer lint           # Pint 自動整形
composer types:check    # PHPStan (Larastan) level 8
composer ci:check       # フロント側 lint/format/types チェック + composer test
npm run lint            # ESLint --fix
npm run format          # Prettier (resources/ 配下)
npm run types:check     # tsc --noEmit
npm run build           # Vite ビルド(Feature テストは build 済みアセットが前提)
composer run dev        # 開発サーバ一式 (php artisan dev)
```

## 開発プロセス

実装フェーズは [docs/dev-process.md](docs/dev-process.md) の自律運転指針に従う: 1 Issue = 1 PR、TDD、PR前に /code-review(ドメインロジックは boundary-tester エージェントも)、CIパス後のみマージ。サブエージェントは探索・並列実装が Sonnet、批判的レビューが Fable(Haiku不使用)。

## 開発ルール

- **TDDで進める**: ドメインロジック(時刻計算・状態遷移・締め処理)は必ずテストを先に書き、失敗を確認してから実装する
- コミット前に `composer test` を通す。PHPStan の指摘は ignore・baseline・キャストで黙らせず、原因を修正する
- **層の依存は `tests/Arch/` で機械化している**(`composer test` に含まれる)。禁じているのは、ドメイン層 → HTTP / サービス層 / Inertia、サービス層 → レスポンス組み立て、両層 → `Facades\Auth` `Facades\Request` とグローバルヘルパ(`auth()` `request()` など)、Enum → Eloquent / Models
  - **`Facades\DB` `Facades\Log` と Eloquent はドメイン層でも許している**(ドメインが Punch モデルを扱うため)。守備範囲を広げるときはテストを先に足す
- 認証必須ルートのコントローラでは `$request->user()` を直接使わず、基底 `Controller::authenticatedUser()` を使う(null 型を排除するため)
- モデルの mass assignment / hidden 属性は Laravel 13 の PHP 属性(`#[Fillable]` `#[Hidden]`)で宣言する(スターターキットの流儀に合わせる)
- マイグレーションは削除・書き換えせず、常に新規ファイルで変更する
- Issue 駆動で開発し、機能単位で PR を作る
- **要件を検査するテストは、先頭の docblock に `@requirement F-xx` を書く**。要件 (docs/requirements.md) に検査が1本も無い状態を `tests/Arch/SpecCoverageTest.php` が落とす
  - スターターキット由来の認証・設定テストなど、要件に紐づかないものは不要
  - タグは**代表的なテストに付ける**ものであって、要件からテストへの完全な逆引きではない

## ドメイン用語

| 用語 | 英語 | 意味 |
|------|------|------|
| 打刻 | punch | 出勤・退勤・休憩の時刻記録。1操作=1レコード |
| 勤怠 | attendance | 1人×1日の労働記録(打刻から導出) |
| 修正申請 | correction request | 打刻の修正を上長承認で行うワークフロー |
| 締め | closing | 月次で勤怠を確定する処理。締め後は打刻・修正申請とも不可(変更は締め解除のみ) |
| 丸め | rounding | 既定は丸めなし(分単位)。通達準拠の月次丸め(30分未満切捨て/以上切上げ)のみ config で許可 |
| アサイン | assignment | 常駐先(客先)への配属。期間と精算幅を持つ。打刻とはFKで結ばず期間突合で導出 |
| 精算幅 | settlement range | SES契約の月間稼働時間の下限〜上限(例: 140〜180h) |
| 勤務表 | work report | 客先提出用の月次稼働報告。打刻からの導出値(請求用ビュー) |

## 設計ドキュメント

`docs/` 配下に要件定義・ER図・状態遷移図・ADR を置く。設計判断を変えたときは対応する ADR を追加する。
