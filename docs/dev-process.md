# 実装フェーズの自律運転指針

Claude Code を用いた実装フェーズの運転ルール。「自律で回す単位を 1 Issue = 1 PR に固定し、品質ゲートを機械化し、モデルとサブエージェントを役割で使い分ける」。

## 基本ループ(1 Issue = 1 PR)

```
Issue 作成 → ブランチ → 実装計画(設計ドキュメントとの整合確認)
→ TDD(テスト先行 → 失敗確認 → 実装 → composer test)
→ セルフレビュー(/code-review、ドメインロジックは境界値レビュアーも)
→ PR 作成 → CI 待ち → マージ → 結果報告 → 次の Issue へ
```

- 1周ごとに結果を報告する。連続実行はユーザーの指示による
- コミットは意味のある単位で分割し、PR 本文に「テスト観点」を必ず書く

### 停止してユーザーに確認する条件(これ以外では止まらない)

1. 設計ドキュメント(ADR)の判断を覆す必要が生じたとき
2. スコープの増減が必要になったとき
3. CI 失敗が2回連続で自力解決できないとき

## モデルの使い分け

| 役割 | モデル | 理由 |
|------|--------|------|
| メインセッション(設計判断・ドメイン実装・統合) | Fable 5 | 時刻計算・状態機械など誤りが高くつく中核 |
| コードベース探索・影響範囲調査(サブエージェント) | Sonnet 5 | 文脈を汚さない委任調査。速度・コスト効率 |
| 設計確定後の独立タスクの並列実装(サブエージェント) | Sonnet 5 | 手数仕事。worktree 分離で並列化 |
| 批判的レビュー・境界値検証(サブエージェント) | Fable 5 | レビューの見落としが最も高くつく |

Haiku は使用しない(プロジェクト方針)。

## サブエージェントの活用パターン

- **探索の委任**: 「Fortify のこの挙動はどこで定義されているか」等の調査は読み取り専用エージェント(Sonnet)に委任し、メインの文脈を実装に集中させる
- **境界値レビュアー**(`.claude/agents/boundary-tester.md`): ドメインロジック(打刻状態機械・集計・締め)の PR 前に、ADR-0008 等の仕様に対するテストケースの漏れを敵対的にチェックさせる
- **並列実装は原則しない**: ドメインロジックは依存が強く逐次で進める。例外は「バックエンド確定後の UI 画面複数枚」のような独立タスクのみ
- **/code-review を PR 前に必須実行**し、指摘を潰してから PR を出す
  - 起動時は**リポジトリの絶対パスとブランチを引数で明示**する。複数の作業ディレクトリが登録されているとレビュー対象が別リポジトリに解決され、無関係な差分をレビューして返してくる(実装6・7で2度発生)。返ってきた指摘が対象ファイルと一致しているかを必ず確認する

## 品質ゲート

- PHP 編集ごとの Pint 自動整形(hook、設定済み)
- `composer test` = Pint チェック + PHPStan level 8 + Pest(コミット前必須)
- CI パス後のみマージ。`gh pr checks <PR> --watch --fail-fast` を**パイプせずに**実行し、終了コードで合否を判定してからマージする(`| tail` 等のパイプは exit code を握り潰し、fail のままマージする事故につながる — 実装6で実際に発生した教訓)
- DB 制約(部分一意・EXCLUDE)のテストは CI の PostgreSQL ジョブで実施
- **クエリや DB 制約に触る変更は、PR 前に手元でも PostgreSQL でテストを流す**(`docker compose up -d pgsql` + `DB_CONNECTION=pgsql ... php artisan test`)。SQLite では方言差と DB 制約が露見せず、CI で初めて落ちる
- `composer ci:check` = ESLint + Prettier + tsc + **Vitest** + `composer test`(CI が回すのはこれ)
- **npm の依存を足したら `package-lock.json` は Linux で作り直す**。macOS で `npm install` すると Linux 用の optional 依存(`@emnapi/*` など)が落ち、Docker の `npm ci` が `Missing: ... from lock file` で失敗する(2回踏んだ)

  ```bash
  docker run --rm -v "$PWD":/app -w /app node:24-bookworm-slim npm install --package-lock-only
  ```

  ズレたまま気づかないことがないよう、`composer setup`(CI が回す唯一の npm 手順)は `npm install` ではなく **`npm ci`** を使う。`npm install` はランナー側で lockfile を直してしまい、Docker の `npm ci` で初めて落ちる

### フロントエンドのテスト方針

サーバ側の Pest は `assertInertia` で **props までしか見ない**。props から先(描画)は Vitest + Testing Library で守る。分担は次のとおり。

| 対象 | どこで守るか |
|---|---|
| 権限・集計・打刻の状態遷移 | Pest(Feature / Unit) |
| props の名前と値 | Pest の `assertInertia` |
| 表示フォーマット(`H:mm`・`M/D(曜)`) | Vitest(`tests/js/lib`) |
| props → UI の出し分け | Vitest + Testing Library(`tests/js/pages`) |
| 配色のコントラスト | Vitest(`tests/js/design`)。oklch を sRGB に直して WCAG の比を計算する |
| `aria-label` やラベルの抜け | ESLint(`eslint-plugin-jsx-a11y`) |
| **サーバの props と TS の型の一致** | Pest(生成物の照合)+ `tsc`(型注釈つき生成物の検査) |

- テストは `tests/js/` に置く(`resources/js` は配信物のまま保つ)。実行は `npm run test:js`、書きながら回すなら `npm run test:js:watch`
- ページは props を受け取る素の React コンポーネントなので、Inertia のアプリを立てずに描画できる。`@inertiajs/react` は `tests/js/support/inertia.tsx` に差し替える(vitest.config.ts の alias)
- **`@/routes/**` は Wayfinder の生成物**。クローン直後は `php artisan wayfinder:generate`(または `npm run build`)を先に流さないとページのテストが解決に失敗する
- **画面の分岐を足したらテストも足す**。「状態で出し分ける」「空のときだけ文言を変える」は型では守れない
- 色を触ったら `tests/js/design/contrast.test.ts` が通ることを確認する。目視では 4.5:1 を守れない(PR #45 で `opacity-70` により 2.71:1 まで落ちていた)

#### props と型の突き合わせ (`tests/Feature/PropsContractTest.php`)

`assertInertia` は props の名前と値を見るが TS の型は見ない。`tsc` は手書きの型を見るが、サーバが本当にそれを送るかは見ない。両方が緑でも、コントローラ側の改名で画面に `undefined` が出る。

そこで**実レスポンスの props を型注釈つきの TypeScript として書き出し**、`tests/js/fixtures/props.generated.ts` にコミットする。

- Pest が「サーバの props = コミット済みの生成物」を、`tsc` が「生成物 ⊆ 各ページの `Props` 型」を見る。合わせて「サーバの props が TS の型を満たす」が守られる
- props を変えたら `UPDATE_PROPS=1 php artisan test --filter=props` で更新し、**差分を読んでからコミットする**。生成物が PR の差分に出るので、形の変化がレビューで見える
- 生成物は Prettier の対象外(`.prettierignore`)。整形すると PHP 側の出力と一致しなくなる
- **一覧が空だと入れ子の型は検査されない**。`propsScenario()` は各画面が意味のある状態になるようにデータを作っている。props に配列を足したら、そこに1件以上入るようにシナリオも足すこと
- 時刻は `Carbon::setTestNow` で固定する。相対日付が混ざると生成物が毎日変わる
- **id は明示する**。PostgreSQL のシーケンスはトランザクションのロールバックで戻らないため、DB 任せの採番だと生成物がテストの実行順で変わる。SQLite は rowid を採番し直すので手元では気づけず、CI の PostgreSQL ジョブで初めて落ちた
- **並び順は必ず一意に決まるようにする**。`created_at` や `work_date` だけで並べると同値で順序が決まらず、DB のプラン次第で変わる。`id` の副次キーを添える
- 対象は業務画面のみ。認証・設定まわりのスターターキット由来のページは `UNCOVERED` に理由つきで並べる。ページを足したら `PAGES` か `UNCOVERED` のどちらかに書くまでテストが落ちる
- 名前順の一覧は**照合順序(collation)に依存する**。今の SQLite と CI の PostgreSQL はどちらもコードポイント順で一致するが、ICU の `ja-JP` を使う PostgreSQL では読み順に並ぶため、生成物が丸ごとずれる(props の退行に見える)。丸めの設定も集計値に効くので `phpunit.xml` で固定している

やらないこと: E2E(Playwright)は主要動線が Pest の Feature テストと重複するため入れていない。

## 実装ロードマップ

| # | 内容 | 中心となる設計ドキュメント |
|---|------|--------------------------|
| 1 | マイグレーション+ロール/Policy 基盤 | er-diagram, ADR-0009 |
| 2 | 打刻ドメイン: 状態機械+打刻サービス | state-machines |
| 3 | 月次集計サービス(全境界値) | ADR-0008 |
| 4 | 打刻ダッシュボード+月次勤怠画面 | design-guidelines |
| 5 | 修正申請・承認フロー(全置換+楽観ロック) | state-machines |
| 6 | 締め・CSV出力 | F-06/F-07, ADR-0008 |
| 7 | アラート(F-10)+アサイン・勤務表(F-11) | ADR-0006/0007 |
| 8 | 仕上げ: PostgreSQL CI・デプロイ・スクリーンショット | er-diagram 設計メモ |
