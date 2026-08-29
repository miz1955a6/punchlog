<?php

/**
 * 宣言した機能要件に、検査が1本以上あることを確かめる (Issue #58)。
 *
 * 要件は docs/requirements.md に ID つきで並んでいるが、テスト側にその ID が
 * 書かれていないと、「要件を宣言したのに検査が無い」状態に誰も気づけない。
 *
 * テストファイルの先頭の docblock に `@requirement F-01 F-02` と書くと対応が成立する。
 *
 * **この検査の限界** (レビュー指摘。読む人が誤解しないように明記する):
 *
 * - 見るのは「**検査が存在するか**」だけ。「その検査で十分か」はレビューの仕事
 * - **要件からテストへの完全な逆引きにはならない。** タグは代表的なテストに
 *   付いているだけで、同じ要件を検査する未タグのテストもある
 * - 要件の **ID** の削除・変更は検出するが、**文面の変更は検出しない**。
 *   ID を保ったまま仕様を足しても、既存のタグは有効なままになる
 */
test('docs/requirements.md の全機能要件に、対応するテストがある', function () {
    // Arch スイートはアプリを起動しないので base_path() は使えない
    $root = dirname(__DIR__, 2);
    $spec = (string) file_get_contents("{$root}/docs/requirements.md");

    // 見出しの書き方が想定から外れると黙って取りこぼす。緩い抽出と厳しい抽出を
    // 突き合わせ、食い違いがあれば「要件を読めていない」として落とす
    preg_match_all('/^#{2,6}\s*(F-\S+)/m', $spec, $loose);
    preg_match_all('/^### (F-\d+) (.+)$/m', $spec, $strict, PREG_SET_ORDER);

    $declared = [];
    foreach ($strict as $match) {
        $declared[$match[1]] = trim($match[2]);
    }

    $unreadable = array_diff($loose[1], array_keys($declared));
    expect($unreadable)->toBe([],
        '見出しの書き方が想定と違うため要件を読み取れません (### F-01 名前 の形にしてください): '
        .implode(', ', $unreadable));

    // 1件も拾えていないなら、この検査自体が壊れている。
    // 「対象0件を検査して通る」形にしない
    expect($declared)->not->toBeEmpty('requirements.md から要件 ID を抽出できませんでした');

    $covered = [];
    // glob('**/*.php') は再帰しない (PHP の仕様)。必ず再帰走査を使う
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator("{$root}/tests")
    );

    foreach ($files as $file) {
        // 自分自身の docblock に書いた例を拾わない
        if ($file->getExtension() !== 'php' || $file->getPathname() === __FILE__) {
            continue;
        }

        $code = (string) file_get_contents($file->getPathname());

        // テストを1本も持たないファイルの宣言は数えない。
        // 宣言だけ残してテスト本体を消しても「検査あり」になってしまう
        if (preg_match('/\b(?:test|it)\s*\(/', $code, $first, PREG_OFFSET_CAPTURE) !== 1) {
            continue;
        }

        // 宣言は先頭の docblock だけを見る (本文中の言及やコメントアウトを拾わない)
        $header = substr($code, 0, $first[0][1]);

        if (preg_match_all('/@requirement((?:\s+F-\d+)+)/', $header, $tags)) {
            foreach ($tags[1] as $tag) {
                preg_match_all('/F-\d+/', $tag, $ids);
                $covered = array_merge($covered, $ids[0]);
            }
        }
    }

    $covered = array_unique($covered);

    // 宣言だけあって要件が無い ID も検出する (要件の削除・ID 変更に追随しているか)
    $unknown = array_diff($covered, array_keys($declared));
    expect($unknown)->toBe([], '存在しない要件 ID を参照しています: '.implode(', ', $unknown));

    $missing = [];
    foreach ($declared as $id => $title) {
        if (! in_array($id, $covered, true)) {
            $missing[] = "{$id} {$title}";
        }
    }

    expect($missing)->toBe([]);
});
