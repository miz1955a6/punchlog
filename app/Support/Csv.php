<?php

namespace App\Support;

/**
 * ダウンロード用CSVの生成 (F-07/F-11)。
 * UTF-8 BOM + CRLF (Excel互換)、引用符エスケープ、数式インジェクション対策
 * (= + - @ 等で始まるセルへのアポストロフィ前置) を一元化する。
 */
class Csv
{
    /**
     * @param  array<int, array<int, string>>  $rows
     */
    public static function build(array $rows): string
    {
        return "\u{FEFF}".implode("\r\n", array_map(
            fn (array $row) => implode(',', array_map(
                fn (string $value) => self::cell($value),
                $row,
            )),
            $rows,
        ))."\r\n";
    }

    private static function cell(string $value): string
    {
        if (preg_match('/^[=+\-@\t\r]/', $value) === 1) {
            $value = "'".$value;
        }

        return '"'.str_replace('"', '""', $value).'"';
    }
}
