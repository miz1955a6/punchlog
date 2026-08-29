<?php

/**
 * グローバルヘルパによる暗黙の依存を禁じる (PR #55 のレビュー指摘)。
 *
 * `auth()->id()` は Facade を import しないので、アーキテクチャテストの
 * `toUse` では捕まらない。`toBeUsedIn` に関数名を渡す形も試したが**素通りした**。
 *
 * ソースを直接見るが、正規表現だと文字列やコメントの中の同名に反応する
 * (実際に誤検知した)。**トークン列で見る**ことでそれを避ける。
 *
 * ここが空でないと、ドメイン層がリクエストの文脈に依存し、テストから
 * 呼べない・別の入口から使えないコードになる。
 */
test('ドメイン層とサービス層はリクエスト・認証のグローバルヘルパを使わない', function () {
    // Arch スイートはアプリを起動しないので base_path() は使えない
    $root = dirname(__DIR__, 2);
    $banned = ['auth', 'request', 'response', 'redirect', 'session', 'abort'];
    $offenders = [];

    foreach (['app/Domain', 'app/Services'] as $dir) {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator("{$root}/{$dir}")
        );

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $tokens = array_values(array_filter(
                token_get_all((string) file_get_contents($file->getPathname())),
                fn ($token) => ! is_array($token)
                    || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
            ));

            foreach ($tokens as $index => $token) {
                if (! is_array($token) || $token[0] !== T_STRING) {
                    continue;
                }

                if (! in_array($token[1], $banned, true) || ($tokens[$index + 1] ?? null) !== '(') {
                    continue;
                }

                // メソッド呼び出し・静的呼び出し・関数定義は対象外
                $previous = $tokens[$index - 1] ?? null;
                $isCall = ! is_array($previous)
                    || ! in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true);

                if ($isCall) {
                    $offenders[] = str_replace("{$root}/", '', $file->getPathname())." → {$token[1]}()";
                }
            }
        }
    }

    expect($offenders)->toBe([]);
});
