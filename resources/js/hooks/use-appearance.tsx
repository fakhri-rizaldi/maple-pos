import { router } from '@inertiajs/react';
import { useSyncExternalStore } from 'react';

export type Appearance = 'light' | 'dark';

const listeners = new Set<() => void>();

// The server renders the `dark` class (cookie, signed-in staff screens only); that class is the source of truth.
const read = (): Appearance => (document.documentElement.classList.contains('dark') ? 'dark' : 'light');

const subscribe = (callback: () => void) => {
    listeners.add(callback);

    return () => listeners.delete(callback);
};

/** Put the <html> class and colour-scheme in line with the server's resolved theme. */
export function syncAppearance(mode: Appearance): void {
    document.documentElement.classList.toggle('dark', mode === 'dark');
    document.documentElement.style.colorScheme = mode;
    listeners.forEach((listener) => listener());
}

export function useAppearance() {
    const appearance = useSyncExternalStore(subscribe, read, () => 'light' as Appearance);

    const updateAppearance = (mode: Appearance): void => {
        syncAppearance(mode);
        router.post('/settings/appearance', { appearance: mode }, { preserveScroll: true, preserveState: true });
    };

    return { appearance, updateAppearance } as const;
}
