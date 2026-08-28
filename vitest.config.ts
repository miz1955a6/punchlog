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
        restoreMocks: true,
    },
});
