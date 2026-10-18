# ADR-0011: 公開デモは AWS Lightsail の VPS 1台に compose で載せる

- Status: Accepted
- Date: 2026-10-18

## Context

ポートフォリオとして、ランディングページが案内するデモアカウントで誰でも触れる公開デモが要る。アプリ側の要件は次のとおり([deployment.md](../deployment.md))。

- PostgreSQL 16 以上で、`btree_gist` 拡張が使えること(アサイン期間の EXCLUDE 制約)
- HTTPS(パスキーは Secure Context でしか動かない)
- 既存の `Dockerfile` が CI で検証済みなので、それをそのまま動かせること

検討した候補(料金は 2026-10 時点の調べで、第三者の情報を含む):

| 候補 | 費用 | 問題 |
|---|---|---|
| Render 無料 + Neon 無料 | $0 | 15分無通信でスリープし、復帰に約1分かかる。採用担当が最初に開いたときに待たせる。Neon で `btree_gist` が使えるかは未確認 |
| Render 無料 Postgres | $0 | 作成から30日で期限切れになり、その14日後に削除される |
| Fly.io | Managed Postgres が月 $38 前後〜 | 新規ユーザーの無料枠が無く、DB が高い |
| Laravel Cloud | 月 $5 + 従量 | 構成がリポジトリに残らない(「デプロイ構成を設計した」ことを示す成果物が無い) |
| Cloudflare Containers | 月 $5 + DB 別 | PHP は Workers では動かず Containers が要る。DB は別サービスになり、Worker のルーティングも書く必要がある |
| **AWS Lightsail(1GB)** | **月 $7 前後**(3か月の無料トライアルがあるが、対象プランは情報源で食い違う) | OS・TLS・バックアップを自分で持つ |

## Decision

- **Lightsail の VPS 1台(東京リージョン、メモリ 1GB)**で、Caddy + app + PostgreSQL を compose で動かす([deploy/lightsail/](../../deploy/lightsail/))
- **PostgreSQL はマネージド DB(月 $15〜)を使わず、同じホストのコンテナで動かす**。ローカル・CI と同じイメージなので `btree_gist` が確実に入る
- **TLS は Caddy が終端する**。証明書の取得・更新を自動化でき、設定が数行で済む。アプリはプライベートネットワークからの転送ヘッダだけを信頼する(`bootstrap/app.php`)
- **イメージはサーバーでビルドしない**。CI の `Docker image` ジョブが検証したイメージを GHCR に置き、全ジョブ成功後に `sha-<短縮SHA>` のタグを付ける。サーバーは `deploy.sh <タグ>` で pull → マイグレーション → 切り替えを行う
- 構成そのものを CI で起動して確かめる(`deploy.sh` を使い捨てのレジストリ相手に実行し、Caddy 経由の HTTPS と DB 制約を見る)

## Consequences

- 常時起動になり、コールドスタートが無い。月 $7 前後の固定費がかかる
- **単一障害点**になる。インスタンスが落ちればデモも DB も止まる。公開デモの用途では許容し、実運用に使うなら DB を分離する(マネージド DB や RDS)
- OS の更新、DB のバックアップ(スナップショットや `pg_dump`)、ディスクの監視は人が行う。ここは 👤 のまま残る
- デプロイは手動のまま(SSH でタグを指定する)。自動化は、SSH 鍵を CI に置くことのリスクと合わせて別途判断する
- `deploy.sh` の切り替え中に数秒の停止がある(app コンテナを作り直すため)。公開デモでは許容する
- ロールバックは前のタグで `deploy.sh` を流せばよいが、**マイグレーションは戻らない**。スキーマを変えたリリースより前には戻せない
- 他のホスティングに移す場合も、イメージと `deploy/lightsail/compose.yaml` の環境変数の設計はそのまま流用できる
