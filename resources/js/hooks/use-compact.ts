import { useSyncExternalStore } from 'react';

// True below 1280px (tablets, phones); desktop keeps the tables.
const query = () => window.matchMedia('(max-width: 1279px)');

export function useCompact(): boolean {
    return useSyncExternalStore(
        (cb) => {
            const m = query();
            m.addEventListener('change', cb);
            return () => m.removeEventListener('change', cb);
        },
        () => query().matches,
        () => false,
    );
}
