<?php

/**
 * CLAUDE.md に文章で書いていた層のルールを機械化する (Issue #54)。
 *
 * 自律運転で最も静かに進む劣化は層の崩れ。人間なら気づくが、局所最適で
 * ドメイン層にフレームワークが持ち込まれる。
 *
 * **各ルールは、違反するコードを実際に置いて落ちることを確認してから採用している。**
 * 通っているだけのルールは何も守っていない可能性がある。実際、次の2つは
 * 書けてしまうが検出力がないので採用していない:
 *
 * - `->not->toUse(['Illuminate\Http\Request::user'])` — メソッド単位は解決されない
 * - `->expect(['App\Domain', 'App\Services'])` — **expect の配列形式はルールが適用されない**
 *   (同じ違反を単一名前空間で書くと落ちるのに、配列にすると通る)
 *
 * **守備範囲**: 禁じているのは下に列挙したものだけ。`Facades\DB` `Facades\Log`
 * `Illuminate\Database\Eloquent` は許している (ドメイン層が Punch モデルを扱うため)。
 * グローバルヘルパ (`auth()` `request()`) はクラス参照ではないので `toUse` では
 * 捕まらない。`expect([...])->not->toBeUsedIn(...)` も試したが**素通りした**ため、
 * ソースを直接見る `HelperTest` で塞いでいる。
 */
arch('ドメイン層は HTTP とサービス層に依存しない')
    ->expect('App\Domain')
    ->not->toUse(['Illuminate\Http', 'App\Http', 'App\Services', 'Inertia\Inertia']);

arch('サービス層はレスポンスを組み立てない')
    ->expect('App\Services')
    ->not->toUse(['Inertia\Inertia', 'Illuminate\Http\Response', 'Illuminate\Http\RedirectResponse']);

arch('サービス層は Facade で暗黙の依存を作らない')
    ->expect('App\Services')
    ->not->toUse(['Illuminate\Support\Facades\Auth', 'Illuminate\Support\Facades\Request']);

arch('ドメイン層は Facade で暗黙の依存を作らない')
    ->expect('App\Domain')
    ->not->toUse(['Illuminate\Support\Facades\Auth', 'Illuminate\Support\Facades\Request']);

arch('Enum は Eloquent とモデルに依存しない')
    ->expect('App\Enums')
    ->not->toUse(['Illuminate\Database\Eloquent\Model', 'App\Models']);
