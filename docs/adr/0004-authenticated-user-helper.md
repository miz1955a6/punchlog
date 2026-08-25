# ADR-0004: 認証済みルートでは authenticatedUser() ヘルパーで User を取得する

- Status: Accepted
- Date: 2026-08-26

## Context

`$request->user()` の返り値型は `User|null` であり、auth ミドルウェア配下でも PHPStan level 8 では null の可能性が指摘される。スターターキットは docblock(`@var`)で型を偽ってこれを回避しており、実際に「User が MustVerifyEmail を実装していないのにイベントを発火する」という型の嘘に起因する歪みも見つかった。baseline や `@phpstan-ignore` での抑制は、静的解析を品質ゲートとする本プロジェクトの方針に反する。

## Decision

基底 `Controller::authenticatedUser(Request): User` を導入する。内部で null チェックを行い、null の場合は `AuthenticationException` を投げる。auth 配下のコントローラでは `$request->user()` を直接使わず、必ずこのヘルパーを経由する。

## Consequences

- 「ミドルウェアが保証する非null」という暗黙の前提が、型と例外で明示的になる
- PHPStan level 8 を ignore なしで維持できる
- FormRequest 内(ヘルパーが使えない文脈)では `$this->user()?->id` のように null 安全演算子で扱う
