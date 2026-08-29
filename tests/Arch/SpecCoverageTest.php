<?php

/**
 * 宣言した機能要件に、検査が1本以上あることを確かめる (Issue #58)。
 *
 * 要件は docs/requirements.md に ID つきで並んでいるが、テスト側にその ID が
 * 書かれていないと、「要件を宣言したのに検査が無い」状態に誰も気づけない。
 *
 * **ここが見るのは「検査が存在するか」だけ。**「その検査で十分か」の判定は
 * レビューの仕事であって、機械にはできない。
 *
 * テストファイルの先頭に次を書くと対応が成立する:
 *
 *     @ requirement F-01 F-02       (実際は @ と requirement の間に空白を入れない)
 */
test('docs/requirements.md の全機能要件に、対応するテストがある', function () {
    // Arch スイートはアプリを起動しないので base_path() は使えない
    $root = dirname(__DIR__, 2);

    $spec = (string) file_get_contents("{$root}/docs/requirements.md");
    preg_match_all('/^### (F-\d{2}) (.+)$/m', $spec, $matches, PREG_SET_ORDER);

    $declared = [];
    foreach ($matches as $match) {
        $declared[$match[1]] = trim($match[2]);
    }

    // 要件を1つも拾えていないなら、この検査自体が壊れている。
    // 「対象0件を検査して通る」形にしない
    expect($declared)->not->toBeEmpty('requirements.md から要件 ID を抽出できませんでした');

    $covered = [];
    // glob('**/*.php') は再帰しない (PHP の仕様)。必ず再帰走査を使う
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator("{$root}/tests")
    );

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $code = (string) file_get_contents($file->getPathname());

        if (preg_match_all('/@requirement((?:\s+F-\d{2})+)/', $code, $tags)) {
            foreach ($tags[1] as $tag) {
                preg_match_all('/F-\d{2}/', $tag, $ids);
                $covered = array_merge($covered, $ids[0]);
            }
        }
    }

    $covered = array_unique($covered);

    // 宣言だけあって要件が無い ID も検出する (要件の削除・改名に追随しているか)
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
