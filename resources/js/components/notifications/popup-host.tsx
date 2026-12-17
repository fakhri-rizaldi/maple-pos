import { router, usePage } from '@inertiajs/react';
import { echoIsConfigured, useConnectionStatus, useEcho } from '@laravel/echo-react';
import { useCallback, useEffect, useRef } from 'react';
import { BellIcon } from '@/components/icons';
import { Button } from '@/components/ui/button';
import { toast } from 'sonner';
import { advanceTrack, announce, dismissPopup, getBellCounts, pollTrack, setBellCounts, usePopups, type NotificationItem, type PopupAction } from '@/lib/notifications';
import { printKitchenTickets } from '@/lib/printer';
import { cn } from '@/lib/utils';
import { NotificationIcon, toneBox, toneRing } from './parts';

const POLL_DOWN_MS = 10_000; // websocket down (or no Reverb): the poll is the delivery
const POLL_LIVE_MS = 60_000; // websocket connected: the poll is only a safety net
const SHOW_MS = 15_000;

/**
 * Delivers the signed-in user's notifications to this device: the private channel wakes it at once, and a poll is the safety net
 * (every 10 s while the websocket is down, about every 60 s while it is up, and once when the tab becomes visible).
 * Popups and sounds are shown once per event and only for fresh items (the server decides); the bell counts follow.
 * `placement="kitchen"` keeps the stack in the bottom-left corner, clear of the ticket columns' headers and the sound banner.
 */
export function NotificationHost({ placement = 'top' }: { placement?: 'top' | 'kitchen' }) {
    const props = usePage().props;
    const user = props.auth.user;
    const serverNow = props.notifications?.now;
    const busy = useRef(false);
    const again = useRef<boolean | null>(null); // a push or wake-up that arrived while a poll was running: its answer may not include it
    const live = useRef(false);

    useEffect(() => {
        props.notifications && setBellCounts(props.notifications);
    }, [props.notifications]);

    const poll = useCallback(async (changed = false) => {
        if (!user) return;
        if (busy.current) {
            again.current = (again.current ?? false) || changed;
            return;
        }
        busy.current = true;
        try {
            const t = pollTrack(user.id, serverNow);
            const res = await fetch(`/notifications?after=${encodeURIComponent(t.cursor)}`, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
            if (!res.ok) return;
            const data: { items: NotificationItem[]; unread: number; needs_action: number; now: string } = await res.json();
            const before = getBellCounts();
            setBellCounts(data);
            const fresh = data.items.filter((i) => !t.seen.includes(i.id));
            advanceTrack(t, data.now, fresh.map((i) => i.id));
            fresh.forEach(announce);
            // An open bell list reloads when anything arrived, a count moved (an action was done elsewhere), or the push said "refresh".
            (changed || fresh.length || before.unread !== data.unread || before.needs_action !== data.needs_action) && window.dispatchEvent(new Event('notifications:changed'));
        } catch {
            // Offline for a moment: the next tick tries again.
        } finally {
            busy.current = false;
            if (again.current !== null) {
                const c = again.current;
                again.current = null;
                void poll(c);
            }
        }
    }, [user, serverNow]);

    useEffect(() => {
        if (!user) return;
        let timer: ReturnType<typeof setTimeout>;
        const next = () => {
            timer = setTimeout(async () => {
                document.visibilityState === 'visible' && (await poll());
                next();
            }, live.current ? POLL_LIVE_MS : POLL_DOWN_MS);
        };
        next();
        const wake = () => document.visibilityState === 'visible' && poll();
        document.addEventListener('visibilitychange', wake);
        window.addEventListener('notifications:poll', wake);

        return () => { clearTimeout(timer); document.removeEventListener('visibilitychange', wake); window.removeEventListener('notifications:poll', wake); };
    }, [user, poll]);

    return (
        <>
            {user && echoIsConfigured() && <Live id={user.id} onPush={() => poll(true)} onStatus={(up) => { live.current = up; }} />}
            <PopupStack placement={placement} />
        </>
    );
}

function Live({ id, onPush, onStatus }: { id: number; onPush: () => void; onStatus: (up: boolean) => void }) {
    useEcho(`users.${id}`, 'NotificationPushed', onPush);
    const status = useConnectionStatus();
    useEffect(() => onStatus(status === 'connected'), [status, onStatus]);

    return null;
}

function PopupStack({ placement }: { placement: 'top' | 'kitchen' }) {
    const list = usePopups();

    return (
        <div
            aria-live="polite"
            className={cn(
                'pointer-events-none fixed z-50 flex flex-col gap-3',
                placement === 'kitchen' ? 'bottom-24 left-6 w-[min(340px,calc(100vw-48px))] flex-col-reverse' : 'top-[84px] right-6 w-[min(380px,calc(100vw-32px))] max-md:top-16 max-md:right-4',
            )}
            data-test="popup-stack"
        >
            {list.map((p) => <Popup key={p.id} item={p} ms={placement === 'kitchen' ? 8000 : SHOW_MS} />)}
        </div>
    );
}

/**
 * A "View" link. A panel of the page the user is on (the POS's Incoming) is opened in place: a visit would remount the page and empty the
 * cashier's cart and open dialogs, and a second View to the same address would do nothing. Other pages are visited.
 */
function openPage(url: string) {
    const to = new URL(url, window.location.origin);
    const panel = to.searchParams.get('panel');
    if (panel && to.pathname === window.location.pathname) return void window.dispatchEvent(new CustomEvent('panel:open', { detail: panel }));
    router.visit(url, { preserveScroll: true });
}

/** Design p.32 popup: tone border, icon tile, title and detail, a "sound" tag when it chimed, actions on the right. */
function Popup({ item, ms }: { item: NotificationItem; ms: number }) {
    useEffect(() => {
        const t = setTimeout(() => dismissPopup(item.id), ms);

        return () => clearTimeout(t);
    }, [item.id, ms]);
    const actions: PopupAction[] = item.popup_actions.length ? item.popup_actions : [{ label: 'OK', url: '', method: 'get', data: {}, variant: 'ghost' }];
    const run = (a: PopupAction) => {
        dismissPopup(item.id);
        if (!a.url) return;
        // The card is gone already: if the action is refused (the order was handled meanwhile, a validation message), say so instead of failing silently.
        // HTTP errors (session expired, 403/409) get their toast from the app-wide httpException handler.
        const failed = (errors: Record<string, string>) => toast.error(Object.values(errors)[0] || 'That could not be done. It may already be handled.');
        a.method === 'post'
            ? router.post(a.url, a.data as Record<string, string>, { preserveScroll: true, preserveState: true, onSuccess: (page) => void printKitchenTickets((page.flash.kitchen_orders as number[] | undefined) ?? []), onError: failed, onNetworkError: () => { toast.error('No connection. Try again.'); } })
            : openPage(a.url);
    };

    return (
        <div role="status" className={cn('pointer-events-auto flex flex-col gap-2.5 rounded-lg border bg-card p-4 shadow-e3', toneRing[item.tone])} data-test="popup">
            <div className="flex items-start gap-3">
                <span className={cn('grid size-9 shrink-0 place-items-center rounded-full', toneBox[item.tone])}><NotificationIcon name={item.icon} className="size-[18px]" /></span>
                <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                    <span className="text-body-strong font-normal text-foreground">{item.title}</span>
                    <span className="text-caption text-muted-foreground">{item.detail}</span>
                </div>
                {item.sound && <span className="flex items-center gap-[5px] pr-px text-caption text-muted-foreground"><BellIcon size={12} /> sound</span>}
            </div>
            <div className="flex justify-end gap-2">
                {actions.map((a) => <Button key={a.label} type="button" size="sm" variant={a.variant} className="font-bold shadow-none" onClick={() => run(a)}>{a.label}</Button>)}
            </div>
        </div>
    );
}
