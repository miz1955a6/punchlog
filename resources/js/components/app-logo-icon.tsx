import type { SVGAttributes } from 'react';

/**
 * PunchLog のマーク。打刻 = 時刻を「押す」ことを、ストップウォッチの
 * リングと押し込まれたリューズで表す。小さいサイズでも輪郭が潰れないよう、
 * 要素は3つ (リング・リューズ・針) に絞っている。
 */
export default function AppLogoIcon(props: SVGAttributes<SVGElement>) {
    return (
        <svg
            {...props}
            viewBox="0 0 24 24"
            fill="none"
            xmlns="http://www.w3.org/2000/svg"
        >
            {/* リング (文字盤) */}
            <circle
                cx="12"
                cy="13.5"
                r="7.75"
                stroke="currentColor"
                strokeWidth="2.5"
            />
            {/* 押し込まれたリューズ */}
            <path
                fill="none"
                d="M9.5 2.75h5"
                stroke="currentColor"
                strokeWidth="2.5"
                strokeLinecap="round"
            />
            <path
                fill="none"
                d="M12 2.75v3"
                stroke="currentColor"
                strokeWidth="2.5"
                strokeLinecap="round"
            />
            {/* 針 (9:00 — 始業の時刻) */}
            <path
                fill="none"
                d="M12 9.75v3.75H8.75"
                stroke="currentColor"
                strokeWidth="2.5"
                strokeLinecap="round"
                strokeLinejoin="round"
            />
        </svg>
    );
}
