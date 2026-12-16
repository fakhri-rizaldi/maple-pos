import type { Auth } from '@/types/auth';
import type { ServerNavItem } from '@/types/navigation';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            attendance: { open: boolean; since: string | null; cash_shift_open: boolean } | null;
            notifications: { unread: number; needs_action: number; now: string; receives: string[] } | null;
            nav: ServerNavItem[];
            sidebarOpen: boolean;
            [key: string]: unknown;
        };
    }
}
