import type { AnchorHTMLAttributes, ReactNode } from 'react';
import { vi } from 'vitest';

/**
 * `@inertiajs/react` のテスト用スタブ (vitest.config.ts で差し替える)。
 *
 * ページは props を受け取る素の React コンポーネントなので、Inertia の
 * アプリコンテキストなしで描画できる。ここで用意するのは、ページが実際に
 * 使っている Head / Link / router / usePage だけ。
 */
type PageState = {
    props: Record<string, unknown>;
    url: string;
    component: string;
};

const emptyPage = (): PageState => ({
    props: { errors: {} },
    url: '/',
    component: '',
});

let page = emptyPage();

/** usePage() が返す props を差し替える。errors は既定で空 */
export function setPage(next: Partial<PageState>): void {
    page = { ...emptyPage(), ...next, props: { errors: {}, ...next.props } };
}

export function resetPage(): void {
    page = emptyPage();
}

export function usePage<T = Record<string, unknown>>(): {
    props: T;
    url: string;
    component: string;
} {
    return { ...page, props: page.props as T };
}

export function Head(props: { title?: string; children?: ReactNode }): null {
    void props;

    return null;
}

type Href = string | { url: string; method?: string };

export function Link({
    href,
    children,
    ...rest
}: { href: Href; children?: ReactNode } & Omit<
    AnchorHTMLAttributes<HTMLAnchorElement>,
    'href'
>) {
    return (
        <a href={typeof href === 'string' ? href : href.url} {...rest}>
            {children}
        </a>
    );
}

/**
 * 遷移は起きない。呼ばれたことだけを検証する。
 *
 * `on` はイベント購読の解除関数を返す (use-flash-toast が購読する)。
 * ここにない API を使う画面をテストしたくなったら、本物に合わせて足すこと。
 * 本物の型と突き合わせる仕組みはないため、足りないと実行時に落ちる。
 */
export const router = {
    get: vi.fn(),
    post: vi.fn(),
    patch: vi.fn(),
    put: vi.fn(),
    delete: vi.fn(),
    visit: vi.fn(),
    reload: vi.fn(),
    cancel: vi.fn(),
    flushAll: vi.fn(),
    prefetch: vi.fn(),
    remember: vi.fn(),
    restore: vi.fn(),
    on: vi.fn(() => () => {}),
};
