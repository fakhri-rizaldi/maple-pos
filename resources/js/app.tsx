import { createInertiaApp, router } from '@inertiajs/react';
import { toast } from 'sonner';
import './echo';
import { Toaster } from '@/components/ui/sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import { syncAppearance, type Appearance } from '@/hooks/use-appearance';
import AppLayout from '@/layouts/app-layout';
import GuestLayout from '@/layouts/guest-layout';

void createInertiaApp({
    // The app name is a setting (Settings > General), shared with every page.
    title: (title, page) => (title ? `${title} - ${String(page.props.name)}` : String(page.props.name)),
    layout: (name) => {
        switch (true) {
            case name.startsWith('auth/'):
            case name.startsWith('dev/'):
            case name.startsWith('errors/'): // standalone 404, also for guests
            case name.startsWith('kitchen/'): // full-screen tablet board with its own top bar
            case name.startsWith('queue/'):
            case name.startsWith('receipts/'):
                return null;
            case name.startsWith('guest/'):
                return GuestLayout;
            default:
                return AppLayout;
        }
    },
    strictMode: true,
    withApp(app) {
        return (
            <TooltipProvider delayDuration={0}>
                {app}
                <Toaster />
            </TooltipProvider>
        );
    },
    progress: {
        color: '#4B5563',
    },
});

// Non-Inertia error responses (403, 404, 409, 419, 429, 500) become a calm toast instead of Inertia's raw error modal.
const CALM: Record<number, string> = {
    403: 'You are not allowed to do that.',
    404: 'That is no longer here. Refresh the page.',
    409: 'This changed in the meantime. Refresh and try again.',
    419: 'Your session expired. Refresh the page and try again.',
    429: 'Too many tries. Wait a minute and try again.',
};
// back() needs the page URL; Safari may trim the Referer to the origin, so send it explicitly (server checks same-origin).
router.on('before', (event) => {
    event.detail.visit.headers = { ...event.detail.visit.headers, 'X-Return-To': window.location.href };
});
router.on('httpException', (event) => {
    const { status, data } = event.detail.response;
    const guest = window.location.pathname.startsWith('/t/');
    // Only 403/409 messages are written for people (abort(403, '…'), ConflictHttpException); others are framework text.
    const message =
        typeof data === 'object' && [403, 409].includes(status)
            ? (data.message as string | undefined)
            : undefined;
    toast.error(
        guest && status === 404
            ? "This table's QR code changed. Please ask the staff."
            : message || CALM[status] || 'Something went wrong. Try again.',
    );
    event.preventDefault();
});

// Inertia visits don't re-render the server HTML, so follow the theme each page resolves (login and the TV are always light).
router.on('navigate', (e) => syncAppearance((e.detail.page.props.appearance as Appearance | undefined) ?? 'light'));
