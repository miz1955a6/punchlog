# デプロイ手順

本番環境の要件・手順・チェックリスト。環境変数の雛形は [`.env.production.example`](../.env.production.example) にある。

> このドキュメントは手順書であり、実際のデプロイ(ホスティングの契約・ドメイン・シークレット登録)は未実施。

## Docker

本番と同じ構成(PostgreSQL + nginx/php-fpm)を [`Dockerfile`](../Dockerfile) と [`compose.yaml`](../compose.yaml) で定義している。

```bash
php artisan key:generate      # .env に APP_KEY がなければ先に生成する
docker compose up -d          # pgsql + app が起動する
docker compose exec app php artisan migrate --force
open http://localhost:8000
```

> マイグレーション前はセッション・キャッシュのテーブルがないため、コンテナが healthy でも全ルートが 500 になる。マイグレーションは起動時に自動実行しない(複数インスタンスが同時に起動すると競合するため)。

- イメージは `serversideup/php:8.5-fpm-nginx`(非 root の www-data で動作、コンテナ側は 8080 番)
- アプリのファイルは root 所有・実行ユーザーからは読み取り専用。書き込みが必要な `storage/` と `bootstrap/cache/` だけ www-data 所有にする
- ベースイメージはダイジェストで固定している。更新するときは `docker buildx imagetools inspect <image>:<tag>` で新しいダイジェストを取得して差し替える
- 起動時に `artisan optimize`(設定・ルート・ビュー・イベントのキャッシュ)が走る。マイグレーションだけは自動実行しない
- ビルドは 2 ステージ。Wayfinder の Vite プラグインがビルド中に `php artisan` を呼ぶため、**PHP と Node を同じステージ**に置いている
- 画面タイトルの接尾辞はビルド時に資産へ焼き込まれる。`VITE_APP_NAME` を build-arg で渡さないと "Laravel" になる(Dockerfile で既定値を指定済み)

### ローカルで PostgreSQL 相手にテストする

SQLite では部分一意インデックス以外の DB 制約を検証できず、SQL の方言差も出ない。CI を待たずに手元で確認できる。

```bash
docker compose up -d pgsql    # app は不要
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 \
  DB_DATABASE=punchlog_test DB_USERNAME=punchlog DB_PASSWORD=password \
  php artisan test
```

`punchlog_test` は pgsql の初回起動時に自動で作られる([docker/postgres/create-test-database.sh](../docker/postgres/create-test-database.sh))。開発用の `punchlog` とは別なので、テストの `RefreshDatabase` でデモデータが消えない。

> 初期化スクリプトは**ボリュームの初回作成時にしか走らない**。この定義を入れる前から pgsql を起動していた場合は `docker compose down -v` でボリュームごと作り直す(`database "punchlog_test" does not exist` が出たらこれ)。

## 要件

| 項目 | 要件 | 備考 |
|------|------|------|
| PHP | 8.5 以上 | 拡張: `pdo_pgsql`, `mbstring`, `intl`, `bcmath` |
| Node | 24 | ビルド時のみ。実行時には不要。CI・Dockerfile と揃える(npm のメジャー差でロックファイルが揺れるため) |
| DB | PostgreSQL 16 以上 | `btree_gist` 拡張が必要(後述) |
| Web | HTTPS 必須 | パスキー(WebAuthn)は Secure Context でのみ動作する |

### PostgreSQL の btree_gist 拡張

アサイン期間の重複禁止に EXCLUDE 制約を使っており、マイグレーションが `CREATE EXTENSION IF NOT EXISTS btree_gist` を実行する([ER図](er-diagram.md))。

- 拡張の作成には**スーパーユーザー相当の権限**が必要なマネージドサービスがある(Fly Postgres・Render・Supabase は可、一部の RDS 系はパラメータグループの設定が必要)
- 権限がない場合は、DB 管理者に `CREATE EXTENSION btree_gist;` を先に実行してもらう。拡張さえ入っていればマイグレーションは `IF NOT EXISTS` で通る
- 拡張が使えない環境では EXCLUDE 制約が作られず、期間の重複禁止は**アプリ層の検証のみ**になる(`Assignment::booted` + 社員行のロック)。同時書き込みに対する最後の砦が失われるため、本番では拡張を有効にすること

## デプロイ手順

### 1. 環境変数

`.env.production.example` をもとに、ホスティングのシークレット管理へ登録する。最低限、以下は必ず設定・確認する。

- `APP_KEY` — `php artisan key:generate --show` で生成した値
- `APP_DEBUG=false` — true のままだとスタックトレースと環境変数が露出する
- `APP_URL` — HTTPS の実 URL(署名付き URL・パスキーの RP ID に影響する)
- `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`
- `DB_*` — PostgreSQL の接続情報
- `MAIL_*` — パスワード再設定・メール確認に必要。`log` のままだとメールが飛ばない

### 2. ビルド

```bash
composer install --no-dev --optimize-autoloader
npm ci && npm run build
```

### 3. リリース(デプロイのたびに実行)

```bash
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

`config:cache` 後は `env()` が config 外で機能しなくなる。本アプリは `config/attendance.php` 経由でのみ `env()` を読むため問題ないが、この方針は維持すること。

### 4. 常駐プロセス

| プロセス | コマンド | 用途 |
|---|---|---|
| Web | php-fpm + nginx など | アプリ本体 |
| キュー | `php artisan queue:work` | メール送信(パスワード再設定・メール確認) |
| スケジューラ | `php artisan schedule:run` を毎分 | 現時点で定期ジョブはないが、将来の日次集計・通知用 |

キュー・スケジューラは、メール送信を使わない構成なら省略できる。

### 5. 初期データ

管理者ユーザーを作る専用シーダーは用意していない。初回のみ tinker で作成する。

**`User::create([...])` では作れない。** mass assignment を `#[Fillable(['name', 'email', 'password'])]` に絞っているため、`role` と `email_verified_at` は**黙って捨てられる**(権限の昇格を一括代入で起こさないための設計)。`role` カラムは `default('employee')` の NOT NULL なので、捨てられた結果は**エラーにならず一般社員として保存される** — ログインも打刻もできてしまうため、作成した本人が失敗に気づけない。属性は個別に代入する。

```php
$user = new App\Models\User();
$user->name = '管理者';
$user->email = 'admin@example.com';
$user->password = '...';                       // casts の 'hashed' が保存時にハッシュ化する
$user->role = App\Enums\Role::Admin;          // ← Fillable 外。個別代入でのみ入る
$user->email_verified_at = now();              // ← 同上
$user->save();

$user->fresh()->isAdmin();   // true になることを確認する。false なら role が既定値のまま
```

### 6. 公開デモとしてデプロイする場合

ポートフォリオの公開デモは、ランディングページが案内するデモアカウントが使えることが前提になる。この用途に限り `DemoSeeder` を1度だけ流す。

```bash
APP_ENV=local php artisan db:seed --force   # DatabaseSeeder は local / testing でのみ DemoSeeder を呼ぶ
```

- 固定パスワード `password` の社員を7名作る。**業務データを入れる本番環境では絶対に実行しない**
- 既存ユーザーがいる DB ではスキップされる(二重投入で壊れない)
- デモデータは当月・前月の打刻を作るため、月が変わったら流し直すと画面が埋まったままになる

実運用として使う場合は、この手順を飛ばして前項の tinker で管理者だけを作る。

## ホスティング別のメモ

### AWS Lightsail(公開デモの採用先)

選定の経緯は [ADR-0011](adr/0011-public-demo-on-lightsail.md)。構成ファイルは [`deploy/lightsail/`](../deploy/lightsail/) にある。

```
インターネット ──443──▶ caddy (TLS 終端・証明書の自動取得) ──8080──▶ app ──▶ pgsql
```

- app と pgsql はポートを公開しない。外から届くのは caddy だけ
- イメージはサーバーでビルドしない。main の CI が全ジョブ成功後に `ghcr.io/miz1955a6/punchlog:sha-<短縮SHA>` を公開する(Actions の実行結果の Summary にデプロイ用のコマンドが出る)
- この構成は CI の `Docker image` ジョブが毎回 `deploy.sh` で起動し、Caddy 経由の HTTPS と DB 制約まで確かめている

#### 初回セットアップ

1. **インスタンスを作る**: リージョンは東京(`ap-northeast-1`)、OS は Ubuntu 24.04 LTS、プランは**メモリ 1GB 以上**(512MB だと PostgreSQL と php-fpm の同居が苦しい)
2. **静的 IP を作ってアタッチする**(アタッチ中は無料。外すと課金される)
3. **ファイアウォール**(Lightsail の Networking タブ): HTTP 80 と HTTPS 443 を開ける(HTTP/3 を使うなら UDP 443 も)。**SSH 22 は自分の IP に限定する**
4. **DNS**: ドメインの A レコードを静的 IP に向ける。Caddy は起動時に Let's Encrypt から証明書を取るので、**DNS が向いてから**起動する
5. **スワップを作る**(1GB のメモリではマイグレーションと稼働中のアプリが重なると足りなくなりうる)
   ```bash
   sudo fallocate -l 1G /swapfile && sudo chmod 600 /swapfile
   sudo mkswap /swapfile && sudo swapon /swapfile
   echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
   ```
6. **Docker を入れる**: [公式の手順](https://docs.docker.com/engine/install/ubuntu/)で Docker Engine と Compose プラグインを入れ、`sudo usermod -aG docker ubuntu` の後に再ログインする
7. **構成ファイルを置く**(サーバーにリポジトリは要らない)
   ```bash
   # 手元から
   ssh ubuntu@<静的IP> mkdir -p punchlog
   scp deploy/lightsail/{compose.yaml,Caddyfile,deploy.sh,.env.example} ubuntu@<静的IP>:punchlog/
   ```
8. **`.env` を作る**(サーバー上で)
   ```bash
   cd ~/punchlog && cp .env.example .env && chmod 600 .env
   ```
   最低限 `APP_KEY`(手元で `php artisan key:generate --show`)・`APP_URL`(`https://` から始まる実 URL)・`DB_PASSWORD`(`openssl rand -base64 32` など)を埋める。`APP_URL` は Caddy のサイトアドレスにもなる
9. **GHCR にログインする**: リポジトリが private なのでイメージも private になる。GitHub で **`read:packages` だけ**を付けた classic の Personal Access Token を作り、サーバーでログインする
   ```bash
   docker login ghcr.io --username miz1955a6   # パスワードに PAT を貼る
   ```
   認証情報は `~/.docker/config.json` に保存される。PAT は読み取り専用にし、有効期限を付ける
10. **デプロイする**
    ```bash
    ./deploy.sh sha-1a2b3c4   # CI の Summary に出たタグ
    ```
11. **初期データ**: 公開デモなら [前述の DemoSeeder](#6-公開デモとしてデプロイする場合) をコンテナ内で流す
    ```bash
    docker compose run --rm -e APP_ENV=local app php artisan db:seed --force
    ```
    実運用なら tinker で管理者だけを作る(`docker compose exec app php artisan tinker`)
12. [デプロイ前チェックリスト](#デプロイ前チェックリスト)を確認する

#### 更新

main にマージ → CI の `Publish image` が通る → サーバーで `./deploy.sh <新しいタグ>`。

- `deploy.sh` は pull → マイグレーション → 切り替えの順に進み、**全部成功したときだけ** `.env` の `APP_IMAGE_TAG` を書き換える。失敗したときの状態は段階で異なる
  | 失敗した段階 | 状態 |
  |---|---|
  | pull | 何も変わらない |
  | マイグレーション | アプリは前のバージョンのまま動く。**失敗したものより前のマイグレーションは適用済みで残る** |
  | 切り替え(新しい app が healthy にならない) | 前のタグで app を作り直して戻す。**マイグレーションは適用済みのまま**なので、前のコードが新しいスキーマで動く |
- 切り替え時に app コンテナを作り直すため、数秒止まる
- **ロールバック**は前のタグを指定して `deploy.sh` を流す。ただし**マイグレーションは戻らない**ので、スキーマを変えたリリースより前には戻せない

#### 運用

- **バックアップ**: Lightsail のスナップショット(自動スナップショットも設定できる。保存容量に応じて課金)か、`pg_dump` を手元に取る
  ```bash
  docker compose exec -T pgsql pg_dump -U punchlog punchlog | gzip > punchlog-$(date +%F).sql.gz
  ```
- **ログ**: `docker compose logs -f app`。各コンテナのログは 10MB × 3 世代でローテーションする
- **OS の更新**: `sudo apt update && sudo apt upgrade` を定期的に行う(`unattended-upgrades` はセキュリティ更新を自動で入れる)
- **インスタンスを止めても課金は続く**。不要になったらスナップショットを取ってから削除する

### Fly.io

- リポジトリの `Dockerfile` をそのまま使える。`fly launch --no-deploy` で `fly.toml` だけ生成し、リージョンは `nrt`(東京)を選ぶ
- 内部ポートは **8080**(イメージが非 root で動くため)。`fly.toml` の `internal_port` を 8080 にする
- `fly postgres create` で DB を作り、`fly postgres attach` でアプリに接続する(`DATABASE_URL` が入る。本アプリは `DB_*` を使うため、`fly secrets set` で個別に設定するか `DB_URL` を使う)
- リリースコマンド(`[deploy] release_command`)に `php artisan migrate --force` を設定する
- `btree_gist` は Fly Postgres の `postgres` ユーザーで作成できる

### Render

- `render.yaml` に Web Service(Docker)+ PostgreSQL を宣言する。Docker ランタイムならリポジトリの `Dockerfile` がそのまま使え、ポートは 8080
- 無料の PostgreSQL インスタンスは**作成から30日で期限切れ**になり、14日の猶予の後に削除される(2024-05 に 90日から短縮)。ポートフォリオの常設公開には有料プランか別サービスを検討する
- リリース時に `php artisan migrate --force` を流す(Pre-Deploy Command)

### Laravel Cloud

- リポジトリを接続するだけで PHP・Node のビルドと PostgreSQL が構成される
- 設定ファイルがリポジトリに残らないため、ポートフォリオとして「デプロイ構成を設計した」ことを示す成果物は少ない

## デプロイ前チェックリスト

- [ ] `APP_DEBUG=false` / `APP_ENV=production`
- [ ] `APP_KEY` を設定済み(未設定だとセッションと暗号化が壊れる)
- [ ] HTTPS で配信され、`SESSION_SECURE_COOKIE=true`
- [ ] PostgreSQL に `btree_gist` が入っており、`assignments_no_overlap` 制約が作られている
  ```sql
  SELECT conname FROM pg_constraint WHERE conname = 'assignments_no_overlap';
  ```
- [ ] `punches_daily_bound_unique` / `correction_requests_pending_unique` の部分一意インデックスが存在する
  ```sql
  SELECT indexname FROM pg_indexes WHERE indexname LIKE '%_unique';
  ```
- [ ] 祝日カレンダー(`config/attendance.php` の `holidays`)に**来年分**が入っている。欠けているとアラート画面の該当セクションが縮退する([ADR-0006](adr/0006-alerts-in-scope.md))
- [ ] メール送信が届く(パスワード再設定を1度試す)
- [ ] 用途に応じたシード状態になっている
  - 実運用: `DemoSeeder` を実行していない(固定パスワードのアカウントが存在しない)
  - 公開デモ: `DemoSeeder` を実行済みで、ランディングページが案内するアカウントでログインできる
- [ ] 自己登録(`/register`)が開いていないことを、デプロイ先の環境で確認する。コード上は閉じてあり(`tests/Feature/Auth/SelfRegistrationClosedTest.php` が退行を止める)、ユーザーは管理者が登録する(F-09)。プロキシや古いビルドで復活していないかは環境ごとに見る
