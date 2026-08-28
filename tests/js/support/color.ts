import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

export type Rgb = [number, number, number];

/** `oklch(0.52 0.096 216)` と `oklch(47.3% 0.137 46.201)` の両方を読む */
export function parseOklch(value: string): { l: number; c: number; h: number } {
    if (value.includes('/')) {
        // 透明度つきは下地と合成しないと比が出せない。黙って落とすと
        // コントラストを過大評価するので、読めないものとして扱う
        throw new Error(`透明度つきの oklch は composite で扱うこと: ${value}`);
    }

    const match = value.match(
        /oklch\(\s*([\d.]+%?)\s+([\d.]+)\s+([\d.]+)\s*\)/i,
    );

    if (!match) {
        throw new Error(`oklch として読めません: ${value}`);
    }

    const [, rawL, c, h] = match;

    return {
        l: rawL.endsWith('%') ? Number(rawL.slice(0, -1)) / 100 : Number(rawL),
        c: Number(c),
        h: Number(h),
    };
}

const gamma = (channel: number): number =>
    channel <= 0.0031308
        ? 12.92 * channel
        : 1.055 * channel ** (1 / 2.4) - 0.055;

/** OKLCh → sRGB (0〜1)。色域外は 0〜1 に丸める (ブラウザの表示と揃える) */
export function oklchToSrgb(value: string): Rgb {
    const { l, c, h } = parseOklch(value);
    const radians = (h * Math.PI) / 180;
    const a = c * Math.cos(radians);
    const b = c * Math.sin(radians);

    const lms = [
        (l + 0.3963377774 * a + 0.2158037573 * b) ** 3,
        (l - 0.1055613458 * a - 0.0638541728 * b) ** 3,
        (l - 0.0894841775 * a - 1.291485548 * b) ** 3,
    ];

    const linear: Rgb = [
        4.0767416621 * lms[0] - 3.3077115913 * lms[1] + 0.2309699292 * lms[2],
        -1.2684380046 * lms[0] + 2.6097574011 * lms[1] - 0.3413193965 * lms[2],
        -0.0041960863 * lms[0] - 0.7034186147 * lms[1] + 1.707614701 * lms[2],
    ];

    return linear.map((channel) =>
        Math.min(1, Math.max(0, gamma(channel))),
    ) as Rgb;
}

/** 半透明の面を下地に重ねた実効色 (bg-amber-500/15 のような指定を再現する) */
export function composite(over: Rgb, alpha: number, under: Rgb): Rgb {
    return over.map(
        (channel, index) => channel * alpha + under[index] * (1 - alpha),
    ) as Rgb;
}

const toLinear = (channel: number): number =>
    channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;

export function relativeLuminance([r, g, b]: Rgb): number {
    return 0.2126 * toLinear(r) + 0.7152 * toLinear(g) + 0.0722 * toLinear(b);
}

/** WCAG のコントラスト比 */
export function contrastRatio(a: Rgb, b: Rgb): number {
    const [light, dark] = [relativeLuminance(a), relativeLuminance(b)].sort(
        (x, y) => y - x,
    );

    return (light + 0.05) / (dark + 0.05);
}

const read = (path: string): string =>
    readFileSync(resolve(import.meta.dirname, '../../..', path), 'utf-8');

/** CSS のセレクタ直下のカスタムプロパティを取り出す */
export function cssTokens(
    path: string,
    selector: string,
): Record<string, string> {
    const css = read(path);
    const start = css.indexOf(`${selector} {`);

    if (start === -1) {
        throw new Error(`${selector} が ${path} にありません`);
    }

    const block = css.slice(start, css.indexOf('\n}', start));
    const tokens: Record<string, string> = {};

    for (const [, name, value] of block.matchAll(/--([\w-]+):\s*([^;]+);/g)) {
        tokens[name] = value.trim();
    }

    return tokens;
}

/** Tailwind のパレット (バッジの色は app.css ではなくこちらに載っている) */
export function tailwindPalette(): Record<string, string> {
    return cssTokens('node_modules/tailwindcss/theme.css', '@theme default');
}
