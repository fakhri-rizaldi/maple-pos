import type { InertiaLinkProps } from '@inertiajs/react';
import { clsx } from 'clsx';
import type { ClassValue } from 'clsx';
import { extendTailwindMerge } from 'tailwind-merge';

// Maple type-scale names (--text-*) are font sizes, not colours, so they must not clobber text-<colour>.
const twMerge = extendTailwindMerge({
    extend: {
        classGroups: {
            'font-size': [{ text: ['display', 'h1', 'brand', 'h2', 'h3', 'h4', 'body-lg', 'label', 'price', 'body-strong', 'body', 'button', 'body-sm', 'caption', 'overline', 'numeric'] }],
        },
    },
});

export function cn(...inputs: ClassValue[]) {
    return twMerge(clsx(inputs));
}

export function toUrl(url: NonNullable<InertiaLinkProps['href']>): string {
    return typeof url === 'string' ? url : url.url;
}

/** Idempotency key; the fallback covers http:// LAN tablets where crypto.randomUUID is missing (non-secure context). */
export const uuid = (): string =>
    crypto.randomUUID?.() ??
    '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, (c) => (Number(c) ^ (crypto.getRandomValues(new Uint8Array(1))[0] & (15 >> (Number(c) / 4)))).toString(16));
