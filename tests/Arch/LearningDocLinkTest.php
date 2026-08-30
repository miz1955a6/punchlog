<?php

/**
 * 学習ノート (docs/learning/) の実物リンクが、コードとずれていないことを確かめる。
 *
 * 学習ノートは**コードとずれると価値が反転する**(間違ったことを覚える)。
 * 行番号は使わず「ファイル + シンボル」で参照し、両方の実在を検査する。
 *
 * 書式 (docs/learning/README.md に明記):
 *
 *     **実物**: `app/Domain/Attendance/WorkSession.php` の `isComplete()`
 *     **実物**: `resources/css/app.css`
 *
 * シンボルは省略できる (ファイル全体を指す場合)。
 */
test('学習ノートの実物リンクが存在する', function () {
    // Arch スイートはアプリを起動しないので base_path() は使えない
    $root = dirname(__DIR__, 2);
    $dir = "{$root}/docs/learning";

    expect(is_dir($dir))->toBeTrue("{$dir} がありません");

    $problems = [];
    $checked = 0;

    foreach (glob("{$dir}/*.md") ?: [] as $doc) {
        $text = (string) file_get_contents($doc);
        $name = basename($doc);

        // 緩い抽出と厳しい抽出を突き合わせ、書式から外れた行を「読めていない」と
        // して落とす (拾えなかったものが存在しないことになるのを防ぐ)
        preg_match_all('/^\*\*実物\*\*:.*$/m', $text, $loose);
        preg_match_all(
            '/^\*\*実物\*\*: `([^`]+)`(?: の `([^`(]+)(?:\(\))?`)?\s*$/m',
            $text,
            $strict,
            PREG_SET_ORDER
        );

        if (count($loose[0]) !== count($strict)) {
            $problems[] = "{$name}: 実物リンクの書式が想定と違う行があります "
                .'(**実物**: `パス` の `シンボル` の形にしてください)';

            continue;
        }

        foreach ($strict as $match) {
            $checked++;
            $path = $match[1];
            $symbol = $match[2] ?? null;

            if (! is_file("{$root}/{$path}")) {
                $problems[] = "{$name}: ファイルがありません — {$path}";

                continue;
            }

            if ($symbol !== null && ! str_contains((string) file_get_contents("{$root}/{$path}"), $symbol)) {
                $problems[] = "{$name}: シンボルが見つかりません — {$path} の {$symbol}";
            }
        }
    }

    // 1件も検査していないなら、この検査自体が壊れている
    expect($checked)->toBeGreaterThan(0, '実物リンクを1件も検出できませんでした');
    expect($problems)->toBe([]);
});
