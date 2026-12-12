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
