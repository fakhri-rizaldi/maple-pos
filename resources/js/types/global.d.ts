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
            /** Public identity (guests see it too). */
            brand: { outlet_name: string; short_name: string; logo_url: string | null; mark_url: string | null; whatsapp: string | null; whatsapp_url: string | null };
            auth: Auth;
            attendance: { open: boolean; since: string | null; cash_shift_open: boolean } | null;
            notifications: { unread: number; needs_action: number; now: string; receives: string[] } | null;
            nav: ServerNavItem[];
            sidebarOpen: boolean;
            [key: string]: unknown;
        };
    }
}
