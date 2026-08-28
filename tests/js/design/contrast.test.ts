import { describe, expect, it } from 'vitest';
import {
    composite,
    contrastRatio,
    cssTokens,
    oklchToSrgb,
    tailwindPalette,
} from '../support/color';
import type { Rgb } from '../support/color';

/**
 * 配色のコントラストを機械で守る。design-guidelines.md の「本文は 4.5:1 以上」は
 * 目視では守れず、PR #45 では無効グループの opacity-70 で 2.71:1 まで落ちていた。
 *
 * 色は oklch で書かれているので sRGB に直してから WCAG の比を出す。半透明の面
 * (bg-amber-500/15 など) は下地に重ねた実効色で測る。
 */
const light = cssTokens('resources/css/app.css', ':root');
const dark = cssTokens('resources/css/app.css', '.dark');
const palette = tailwindPalette();

/** 本文として読ませる組み合わせの下限 (WCAG AA) */
const MIN_TEXT = 4.5;

/** 面と文字が対になっているトークン */
const tokenPairs: [foreground: string, background: string][] = [
    ['foreground', 'background'],
    ['card-foreground', 'card'],
    ['popover-foreground', 'popover'],
    ['muted-foreground', 'background'],
    ['muted-foreground', 'card'],
    // bg-muted の上の text-muted-foreground (精算幅バッジ・打刻の状態)。
    // 面が明るいぶんいちばん厳しく、ここだけ 4.34:1 で落ちていた
    ['muted-foreground', 'muted'],
    // destructive の Alert 本文 (打刻エラー・営業日エラー)
    ['destructive-foreground', 'card'],
    ['primary-foreground', 'primary'],
    ['secondary-foreground', 'secondary'],
    ['accent-foreground', 'accent'],
    ['sidebar-foreground', 'sidebar'],
    ['sidebar-accent-foreground', 'sidebar-accent'],
    ['sidebar-primary-foreground', 'sidebar-primary'],
];

const themes: [name: string, tokens: Record<string, string>][] = [
    ['ライト', light],
    ['ダーク', dark],
];

describe('配色トークンのコントラスト', () => {
    it('sRGB への変換がドキュメントの実測値と一致する', () => {
        // design-guidelines.md はアクセント色を #00768C と書いている。
        // ここがずれていたら以下の測定はすべて意味を失う
        expect(
            oklchToSrgb(light.primary).map((channel) =>
                Math.round(channel * 255),
            ),
        ).toEqual([0x00, 0x76, 0x8c]);
    });

    it('ライトとダークで同じトークンを定義する (radius は共通なので片方だけ)', () => {
        const lightKeys = Object.keys(light).filter((key) => key !== 'radius');

        expect(lightKeys.sort()).toEqual(Object.keys(dark).sort());
    });

    describe.each(themes)('%s', (_name, tokens) => {
        it.each(tokenPairs)('%s は %s の上で 4.5:1 以上', (fg, bg) => {
            expect(
                contrastRatio(oklchToSrgb(tokens[fg]), oklchToSrgb(tokens[bg])),
            ).toBeGreaterThanOrEqual(MIN_TEXT);
        });

        it('destructive の Alert 本文は 80% でも読める', () => {
            // alert.tsx は本文を text-destructive-foreground/80 で描く
            const text = composite(
                oklchToSrgb(tokens['destructive-foreground']),
                0.8,
                oklchToSrgb(tokens.card),
            );

            expect(
                contrastRatio(text, oklchToSrgb(tokens.card)),
            ).toBeGreaterThanOrEqual(MIN_TEXT);
        });

        it('destructive のバッジとボタン (白文字) が読める', () => {
            // badge.tsx / button.tsx は bg-destructive text-white。
            // ダークだけ dark:bg-destructive/60 と薄くなる
            const surface = composite(
                oklchToSrgb(tokens.destructive),
                tokens === dark ? 0.6 : 1,
                oklchToSrgb(tokens.card),
            );

            expect(
                contrastRatio(oklchToSrgb('oklch(1 0 0)'), surface),
            ).toBeGreaterThanOrEqual(MIN_TEXT);
        });

        it('無効グループの面 (bg-muted/40) でも説明文が読める', () => {
            // 面を薄くする方法で区別する。全体を opacity で落とすと文字が沈む
            const surface = composite(
                oklchToSrgb(tokens.muted),
                0.4,
                oklchToSrgb(tokens.card),
            );

            expect(
                contrastRatio(oklchToSrgb(tokens['muted-foreground']), surface),
            ).toBeGreaterThanOrEqual(MIN_TEXT);
        });
    });
});

/** 状態バッジは Tailwind のパレットを 15% で敷き、文字は濃淡で切り替えている */
const badges: [hue: string, lightShade: string, darkShade: string][] = [
    ['amber', '800', '400'],
    ['red', '800', '400'],
    ['green', '800', '400'],
];

describe('状態バッジのコントラスト', () => {
    it.each(badges)(
        '%s のバッジはライト/ダークとも 4.5:1 以上',
        (hue, lightShade, darkShade) => {
            const measure = (
                tokens: Record<string, string>,
                shade: string,
            ): number => {
                const tint: Rgb = composite(
                    oklchToSrgb(palette[`color-${hue}-500`]),
                    0.15,
                    oklchToSrgb(tokens.card),
                );

                return contrastRatio(
                    oklchToSrgb(palette[`color-${hue}-${shade}`]),
                    tint,
                );
            };

            expect(measure(light, lightShade)).toBeGreaterThanOrEqual(MIN_TEXT);
            expect(measure(dark, darkShade)).toBeGreaterThanOrEqual(MIN_TEXT);
        },
    );
});
