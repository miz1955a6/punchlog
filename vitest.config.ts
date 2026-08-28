import { resolve } from 'node:path';
import react from '@vitejs/plugin-react';
import { defineConfig } from 'vitest/config';

/**
 * フロントエンドのテスト設定。vite.config.ts とは別にする:
 * あちらは Wayfinder が `php artisan` を呼ぶため、テストのたびに PHP を
 * 起動することになる。
 *
 * `@inertiajs/react` はテスト用のスタブに差し替える。ページを単体で描画する
 * のに Inertia のアプリコンテキストを立てる必要がないため。
 */
export default defineConfig({
    plugins: [react()],
    resolve: {
        // `@/` は tsconfig.json の paths と同じ内容を持つ。Vite 側は
        // laravel-vite-plugin が解決するため、ここだけ別に書く必要がある
        alias: [
            {
                find: /^@inertiajs\/react$/,
                replacement: resolve(
                    import.meta.dirname,
                    'tests/js/support/inertia.tsx',
                ),
            },
            {
                find: /^@\//,
                replacement: `${resolve(import.meta.dirname, 'resources/js')}/`,
            },
        ],
    },
    test: {
        environment: 'jsdom',
        setupFiles: ['tests/js/support/setup.ts'],
        include: ['tests/js/**/*.test.{ts,tsx}'],
        // vi.fn() の呼び出し履歴は restoreMocks では消えない (Vitest 3 以降)。
        // clearMocks がないと router の呼び出しが同じファイル内で漏れる
        clearMocks: true,
        restoreMocks: true,
    },
});
