<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/*
 * 本番は TLS を手前のリバースプロキシ (Caddy) が終端し、アプリには平文で届く。
 * プロキシを信頼しないと、アプリは自分を HTTP と認識して http:// の URL を作り、
 * クライアント IP もプロキシのものになる (ログイン試行の制限が全員で共有される)。
 *
 * 一方で、信頼してよいのはプロキシからの接続だけ。インターネットから直接届いた
 * X-Forwarded-* を信じると、IP を偽ってログイン試行の制限をすり抜けられる。
 */

beforeEach(function () {
    Route::get('/__proxy-probe', fn (Request $request) => [
        'secure' => $request->isSecure(),
        'ip' => $request->ip(),
        // ホストはテスト環境の APP_URL に依存するので、スキームだけを見る
        'scheme' => parse_url(url('/login'), PHP_URL_SCHEME),
    ]);
});

function probeFrom(string $remoteAddr): TestResponse
{
    return test()
        ->withServerVariables(['REMOTE_ADDR' => $remoteAddr])
        ->withHeaders([
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-For' => '203.0.113.7',
            'X-Forwarded-Port' => '443',
        ])
        ->getJson('/__proxy-probe');
}

test('プライベートネットワーク上のプロキシからの転送ヘッダは信頼する', function (string $proxy) {
    probeFrom($proxy)->assertExactJson([
        'secure' => true,
        'ip' => '203.0.113.7',
        'scheme' => 'https',
    ]);
})->with([
    'Docker の既定ブリッジ (172.16.0.0/12)' => '172.18.0.3',
    '172.16.0.0/12 の末尾' => '172.31.255.254',
    '10.0.0.0/8' => '10.0.12.34',
    '192.168.0.0/16' => '192.168.1.10',
]);

test('インターネットから直接届いた転送ヘッダは信頼しない', function (string $client) {
    probeFrom($client)->assertExactJson([
        'secure' => false,
        'ip' => $client,
        'scheme' => 'http',
    ]);
})->with([
    'グローバルアドレス' => '198.51.100.20',
    '172.16.0.0/12 の直後' => '172.32.0.1',
    '172.16.0.0/12 の直前' => '172.15.255.255',
    // compose の公開ポート経由の接続も Docker のゲートウェイ (172.x) から届くため、
    // ループバックを信頼する必要はない
    'ループバック' => '127.0.0.1',
]);
