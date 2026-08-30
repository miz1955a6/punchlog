<?php

/**
 * 学習ノート (docs/learning/) の実物リンクが、コードとずれていないことを確かめる。
 *
 * 学習ノートは**コードとずれると価値が反転する**(間違ったことを覚える)。
 * 行番号は使わず「ファイル + シンボル」で参照し、両方の実在を検査する。
 *
 * 書式は docs/learning/README.md に明記。この検査は README 自身を対象から外す
 * (書式の例が「存在しないファイル」として落ちるため)。
 *
 * **過去に踏んだ失敗を避けている**:
 * - `glob('*.md')` は再帰しない → サブディレクトリのノートが検査対象から漏れる
 * - 正規表現で PHP のシンボルを探すと**コメントや文字列の中の同名に反応する**
 *   (tests/Arch/HelperTest.php と同じ理由で token_get_all を使う)
 * - 緩い抽出が厳しい抽出と同じアンカーを共有すると、**書式のズレを検出できない**
 */

/**
 * PHP ファイルが宣言しているシンボル (関数・メソッド・クラス・定数・enum case)。
 *
 * @return list<string>
 */
function declaredSymbols(string $code): array
{
    $tokens = array_values(array_filter(
        token_get_all($code),
        fn ($t) => ! is_array($t) || ! in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
    ));

    $declarators = [T_FUNCTION, T_CONST, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_CASE];
    $names = [];

    foreach ($tokens as $i => $token) {
        if (! is_array($token) || ! in_array($token[0], $declarators, true)) {
            continue;
        }

        $next = $tokens[$i + 1] ?? null;

        if (is_array($next) && $next[0] === T_STRING) {
            $names[] = $next[1];
        }
    }

    return $names;
}

test('学習ノートの実物リンクが存在する', function () {
    // Arch スイートはアプリを起動しないので base_path() は使えない
    $root = dirname(__DIR__, 2);
    $dir = "{$root}/docs/learning";

    expect(is_dir($dir))->toBeTrue("{$dir} がありません");

    $problems = [];
    $perDoc = [];

    // 再帰する。glob('*.md') だとサブディレクトリのノートが漏れる
    $docs = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));

    foreach ($docs as $doc) {
        if ($doc->getExtension() !== 'md' || $doc->getBasename() === 'README.md') {
            continue;
        }

        $text = (string) file_get_contents($doc->getPathname());
        $name = $doc->getBasename();
        $perDoc[$name] = 0;

        // 緩い抽出は**アンカーを共有しない**。行頭以外・記号つき・空白ずれも拾う
        $loose = preg_match_all('/\*\*実物\*\*/', $text);
        preg_match_all(
            '/^\*\*実物\*\*: `([^`]+)`(?: の `([^`(]+)(?:\(\))?`)?(?:\(.*\))?\s*$/m',
            $text,
            $strict,
            PREG_SET_ORDER
        );

        if ($loose !== count($strict)) {
            $problems[] = "{$name}: 実物リンクの書式が想定と違う行があります"
                ." (緩い一致 {$loose} 件 / 厳しい一致 ".count($strict).' 件)';

            continue;
        }

        foreach ($strict as $match) {
            $perDoc[$name]++;
            [$path, $symbol] = [$match[1], $match[2] ?? null];

            if (! is_file("{$root}/{$path}")) {
                $problems[] = "{$name}: ファイルがありません — {$path}";

                continue;
            }

            if ($symbol === null) {
                continue;
            }

            $code = (string) file_get_contents("{$root}/{$path}");
            $found = str_ends_with($path, '.php')
                ? in_array($symbol, declaredSymbols($code), true)
                : str_contains($code, $symbol);

            if (! $found) {
                $problems[] = "{$name}: シンボルが宣言されていません — {$path} の {$symbol}";
            }
        }
    }

    // ノート単位で見る。全体の合計だと、1本まるごと未検査でも気づけない
    $empty = array_keys(array_filter($perDoc, fn ($n) => $n === 0));
    expect($empty)->toBe([], '実物リンクが1件も無いノート: '.implode(', ', $empty));
    expect($perDoc)->not->toBeEmpty('学習ノートを1本も検出できませんでした');
    expect($problems)->toBe([]);
});
