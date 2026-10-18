# PunchLog

中小企業向けの勤怠管理アプリ(ポートフォリオ作品)。打刻・勤怠修正の承認ワークフロー・月次締め・客先常駐(SES)の請求ビューまでを、実務水準の設計とテストで実装しています。

## コンセプト

「多機能さ」ではなく「業務アプリとしての正しさ」に焦点を当てています。

- 勤怠ドメインの複雑さ(日跨ぎ勤務・深夜労働・丸め処理・締め後の変更禁止)を正面から扱う
- 申請 → 承認の状態遷移と権限(一般社員 / 上長 / 管理者)を明確に設計する
- 監査ログにより「誰がいつ何を変更したか」を追跡可能にする

意図的にスコープ外としたもの: 有給・シフト管理、GPS打刻、給与計算(CSV連携までを責務とする)

## 画面

### 打刻(社員)

出勤・退勤・休憩を1画面で完結させる。次に押せる打刻だけを出し、状態機械が許さない打刻はボタンごと出さない。

![打刻画面](public/screenshots/dashboard.jpg)

### 月次勤怠(社員)

日別の実労働・時間外・深夜を H:mm で表示する。退勤打刻のない日は労働時間を算出せず、修正申請への導線を出す。

![月次勤怠画面](public/screenshots/attendance.jpg)

### 修正申請(社員)

打刻を直接編集させず、申請 → 上長承認を経て反映する。承認時は対象勤務日の打刻を全置換する。

![修正申請画面](public/screenshots/corrections.jpg)

### 承認(上長・管理者)

変更前後の打刻を並べて差分を確認してから承認・差戻しする。自分自身の申請は承認できない。

![承認画面](public/screenshots/approvals.jpg)

### メンバー(上長・管理者)

閲覧できるメンバーを一覧する。上長は直属の部下、管理者は全社員が対象。各行から月次勤怠へ入る。

![メンバー一覧画面](public/screenshots/members.jpg)

### アラート(上長・管理者)

打刻・集計からの導出値だけでアラートを組み立てる。専用テーブルも通知基盤も持たない。

![アラート画面](public/screenshots/alerts.jpg)

### 月次締め(管理者)

締めのブロッカー(承認待ちの申請・退勤打刻のない勤務)を提示し、解消するまで締められない。締め済みの月は打刻・申請・承認をすべて拒否する。

![月次締め画面](public/screenshots/closings.jpg)

### ユーザー管理(管理者)

社員アカウントの発行・ロールと上長の設定・無効化を行う。自己登録は開放しない。初期パスワードは自動生成し、1度だけ表示する。

![ユーザー管理画面](public/screenshots/users.jpg)

### アサイン管理(管理者)

常駐先・期間・精算幅を登録し、客先提出用の月次勤務表CSVを出力する。契約情報のため変更は監査ログに残す。

![アサイン管理画面](public/screenshots/assignments.jpg)

### スマートフォン

客先常駐・直行直帰を前提に、打刻と修正申請はスマホ幅を第一に設計している。月次勤怠のような広い表はコンテナ内で横スクロールさせ、ページ自体は横に溢れさせない。

<img src="public/screenshots/dashboard-mobile.jpg" alt="スマートフォン幅の打刻画面" width="320">

## 機能

| ID | 機能 | 権限 |
|----|------|------|
| F-01 | 打刻(出勤・退勤・休憩開始・終了、勤務場所つき) | 社員 |
| F-02 | 月次勤怠の閲覧(自分 / 上長=直属の部下 / 管理者=全社員) | 全員 |
| F-03 | 打刻の修正申請 | 社員 |
| F-04 | 修正申請の承認・差戻し(自己承認の禁止) | 上長・管理者 |
| F-05 | 月次集計(法定内外・深夜・60時間超の割増区分) | 全員 |
| F-06 | 月次締め・締め解除 | 管理者 |
| F-07 | 給与連携CSV出力 | 管理者 |
| F-08 | 監査ログ | 管理者 |
| F-09 | ユーザー管理(登録・ロール/上長の設定・無効化) | 管理者 |
| F-10 | アラート(打刻漏れ・未退勤・残業上限接近) | 上長・管理者 |
| F-11 | 常駐アサイン・勤務表CSV・精算幅ウォッチ | 管理者 |

## ドメイン設計の要点

**打刻イベントを唯一の事実とする** ([ADR-0003](docs/adr/0003-punches-as-source-of-truth.md))
勤怠は `punches` からの導出値で、集計結果は保存しない。修正申請の承認も「集計値の書き換え」ではなく「打刻の全置換」として実装する。集計仕様が変わっても過去データが矛盾しない。

**UTC 保存・JST 判定** ([ADR-0005](docs/adr/0005-timezone-utc-storage-jst-boundaries.md))
`punched_at` は UTC、勤務日 `work_date` は JST 基準。日跨ぎ勤務は出勤日の勤務日に属する。深夜(22-5時)は暦時刻で判定する。

**労働基準法の扱い** ([ADR-0008](docs/adr/0008-aggregation-spec.md))
法定内外は日8時間・週40時間の順で判定し、週の超過は日次に配賦する。給与用の丸めは月次合計への30分単位(昭63.3.14基発150号)のみを許可し、日次の切り捨ては実装しない。請求用の丸めは給与用と独立に設定する。

**SES の二重管理を「導出の二重化」で解く** ([ADR-0007](docs/adr/0007-ses-single-fact-two-views.md))
給与用の月次集計と請求用のアサイン別稼働を、同じ打刻からの2つのビューとして出す。社員に二重入力はさせない。`assignments` から `punches` への外部キーは張らず、勤務日と期間の突合で紐付けを導出する。

**締めと競合制御** ([state-machines.md](docs/state-machines.md))
締めは PostgreSQL のアドバイザリロックで月単位に直列化する(締め=排他、打刻・申請=共有)。修正申請の承認は楽観ロックで、承認中に打刻が変わっていれば弾く。

## 技術スタック

| 領域 | 技術 |
|------|------|
| バックエンド | Laravel 13 / PHP 8.5 |
| フロントエンド | Inertia.js 3 + React 19 + TypeScript + Tailwind 4 + shadcn/ui |
| 認証 | Laravel Fortify(パスキー・2FA 対応) |
| ルーティング連携 | Laravel Wayfinder(型付き TypeScript ルート自動生成) |
| DB | PostgreSQL(ローカル開発・テストは SQLite) |
| テスト | Pest 5(サーバ) / Vitest + Testing Library(フロント) |
| 静的解析 | Larastan (PHPStan) level 8 / tsc |
| フォーマッタ | Pint / Prettier / ESLint |

## 品質ゲート

すべてのコミットは以下を通過しています。

```bash
composer test      # Pint (style) + PHPStan level 8 + Pest
composer ci:check  # 上記 + ESLint + Prettier + tsc --noEmit + Vitest
```

- 静的解析は level 8 を、baseline や ignore なしで維持
- 時刻計算・状態遷移などのドメインロジックはテストファーストで実装
- 性能は非機能要件(50名 × 1年分)を実測して確認。51名・打刻52,200件で、アラート画面 6クエリ / 給与CSV 3クエリ。**クエリ本数が社員数に比例しないことを絶対値でテスト固定**している
- CI は SQLite と **PostgreSQL の2ジョブ**で回す。部分一意インデックス・EXCLUDE 制約・CHECK 制約は SQLite では検証できず、SQL の方言差も露見しないため
- フロントは props から先(描画)を Vitest で守る。サーバ側の Pest は `assertInertia` で props までしか見ないため、表示フォーマット・状態ごとの出し分け・**配色のコントラスト(oklch を sRGB に直して WCAG 比を計算)**をテストで固定している
- **サーバの props と TypeScript の型を突き合わせている**。実レスポンスの props を型注釈つきの TS として書き出してコミットし、`tsc` に検査させる。Inertia は props 名の改名が両方のテストをすり抜けるため

## セットアップ

```bash
composer run setup                     # install + .env 生成 + migrate + フロントビルド
php artisan migrate:fresh --seed       # デモデータ投入(任意)
composer run dev                       # http://localhost:8000
```

Docker で本番と同じ構成(PostgreSQL + nginx/php-fpm)を動かす場合:

```bash
php artisan key:generate               # .env に APP_KEY がなければ先に生成
docker compose up -d
docker compose exec app php artisan migrate --force
docker compose exec -e APP_ENV=local app php artisan db:seed --force   # デモデータ(任意)
```

コンテナは本番と同じ `APP_ENV=production` で動くため、デモデータの投入だけ `APP_ENV=local` を渡す(本番でデモアカウントが生えないようにシーダー側で止めている)。マイグレーション前は全ルートが 500 になる。

`docker compose up -d pgsql` だけ起動すれば、ホストの PHP から PostgreSQL 相手にテストを流せる(詳細は[デプロイ手順](docs/deployment.md))。SQLite では検証できない DB 制約と SQL の方言差を、CI を待たずに確認できる。

デモデータのログイン(パスワードはすべて `password`):

| ロール | メールアドレス | 見どころ |
|--------|----------------|----------|
| 一般社員 | `employee@punchlog.test` | 勤務中の打刻画面・常駐先ありの月次勤怠 |
| 上長 | `manager@punchlog.test` | 承認待ちの修正申請・部下のみのアラート |
| 管理者 | `admin@punchlog.test` | 全社員のアラート・月次締め・アサイン管理 |

## 設計ドキュメント

- [要件定義](docs/requirements.md) — ロール・機能要件・非機能要件・スコープ外
- [市場調査](docs/market-research.md) — 主要勤怠SaaSの機能比較・法的要件・スコープの採否判断
- [ER図](docs/er-diagram.md) — Mermaid によるスキーマ設計と DB 制約の方針
- [状態遷移](docs/state-machines.md) — 修正申請・月次締め・打刻順序
- [デザイン方針](docs/design-guidelines.md) — shadcn/ui 準拠・状態表示規約・レスポンシブ原則
- [ADR(設計判断記録)](docs/adr/) — スタック選定、シングルテナント、打刻を一次データとする方針など
- [技術の学習ノート](docs/learning/) — **判断が要ったところ**だけを、想起の問いつきで残したもの(時刻・DB制約・導出値・型の境界・テスト戦略・Inertia)
- [開発プロセス](docs/dev-process.md) — Issue 駆動・モデル使い分け・品質ゲート
- [振り返り](docs/retrospective.md) — 何が効き、何が効かなかったか。レビュー指摘の推移、再発した事故、**この振り返り自身が同じ失敗をした話**
- [デプロイ手順](docs/deployment.md) — 要件・環境変数・リリース手順・AWS Lightsail での公開デモ・デプロイ前チェックリスト

## 開発プロセス

Claude Code を実務チーム開発を模したプロセスで運用しています。Issue 駆動・PR 単位の開発、CLAUDE.md によるプロジェクト知識の共有、フック・許可リスト・laravel/pao による AI 協働の品質担保など。

各 PR は実装後にセルフレビュー(境界値レビュー用サブエージェント + `/code-review`)を通し、指摘を潰してからマージしています。詳細は [dev-process.md](docs/dev-process.md) と [CLAUDE.md](CLAUDE.md) を参照してください。

運用した結果は [retrospective.md](docs/retrospective.md) に残しています。**既にあるゲートを回すだけでは新しい欠陥は出てこない**(退行しか捕まえない)一方、**ゲートを新しく足す作業そのものが既存の欠陥を掘り出した**という観測や、再発した事故、失敗の傾向を記録しています。振り返りの初稿に確認していない断定が10件以上あり、レビューで覆された件も含めて残しています。
