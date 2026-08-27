# ADR-0010: 締め状態は reopened_at の null 有無で表現する

- Status: Accepted
- Date: 2026-08-27

## Context

当初の設計(er-diagram.md)は closings を1行/月とし、「締め済み = reopened_at が closed_at より新しくない」という時刻比較で状態を導出する想定だった。実装時に、解除と再締め(またはその逆)が同一秒に起きると timestamp の秒精度では順序を判定できず、状態が不定になることが判明した(実装6のテストで検出)。

## Decision

- 締め済み = closings レコードが存在し、**reopened_at が null** であること
- 解除: reopened_at / reopened_by を設定する
- 再締め: closed_at / closed_by を更新し、**reopened_at / reopened_by を null に戻す**
- 締め⇄解除の履歴(いつ誰が何回)は closings には残さず、監査ログ (closing.closed / closing.reopened) が持つ

## Consequences

- 状態判定が時刻比較に依存せず、同一秒の遷移でも常に確定する
- closings の reopened_at は「現在解除中か」のフラグに意味が変わる(最後の解除時刻の恒久記録ではない)。履歴が必要な照会は監査ログを見る
- 状態の参照は必ず `Closing::isClosed()` / `Closing::isMonthClosed()` / `MonthGuard::closedForWrite()` を経由する(生の timestamp 比較を書かない)
