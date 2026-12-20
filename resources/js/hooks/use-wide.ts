import { useCallback, useSyncExternalStore } from 'react';

export function useMedia(query: string): boolean {
    const subscribe = useCallback((cb: () => void) => {
        const m = window.matchMedia(query);
        m.addEventListener('change', cb);
        return () => m.removeEventListener('change', cb);
    }, [query]);

    return useSyncExternalStore(
        subscribe,
        () => window.matchMedia(query).matches,
        () => true,
    );
}

/** True from 1024px: the Order Summary sits beside the menu; below it opens from the order bar. */
export const useWide = () => useMedia('(min-width: 1024px)');
