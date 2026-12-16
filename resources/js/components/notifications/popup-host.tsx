import { router, usePage } from '@inertiajs/react';
import { echoIsConfigured, useEcho } from '@laravel/echo-react';
import { useCallback, useEffect, useRef } from 'react';
import { BellIcon } from '@/components/icons';
import { Button } from '@/components/ui/button';
import { announce, dismissPopup, setBellCounts, usePopups, type NotificationItem, type PopupAction } from '@/lib/notifications';
import { cn } from '@/lib/utils';
import { NotificationIcon, toneBox, toneRing } from './parts';

const POLL_MS = 10_000;
const SHOW_MS = 15_000;

/**
 * Delivers the signed-in user's notifications to this device: the private channel wakes it at once, and a slow poll is the safety net
 * (a dropped websocket, or no Reverb at all). Popups and sounds are shown once per event; the bell counts follow.
 * `placement="kitchen"` keeps the stack in the bottom-left corner, clear of the ticket columns' headers and the sound banner.
 */
export function NotificationHost({ placement = 'top' }: { placement?: 'top' | 'kitchen' }) {
    const props = usePage().props;
    const user = props.auth.user;
    const cursor = useRef(props.notifications?.now ?? new Date().toISOString());
    const seen = useRef(new Set<string>());
    const busy = useRef(false);

    useEffect(() => {
        props.notifications && setBellCounts(props.notifications);
    }, [props.notifications]);

    const poll = useCallback(async () => {
        if (busy.current) return;
        busy.current = true;
        try {
            const res = await fetch(`/notifications?after=${encodeURIComponent(cursor.current)}`, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
            if (!res.ok) return;
            const data: { items: NotificationItem[]; unread: number; needs_action: number } = await res.json();
            setBellCounts(data);
            for (const item of data.items) {
                cursor.current = item.created_at > cursor.current ? item.created_at : cursor.current; // the poll asks for >= this, so a same-second item is never missed; seen ids drop repeats
                if (seen.current.has(item.id)) continue;
                seen.current.add(item.id);
                announce(item);
            }
            data.items.length && window.dispatchEvent(new Event('notifications:changed'));
        } catch {
            // Offline for a moment: the next tick tries again.
        } finally {
            busy.current = false;
        }
    }, []);

    useEffect(() => {
        if (!user) return;
        const tick = setInterval(() => document.visibilityState === 'visible' && poll(), POLL_MS);
        const wake = () => document.visibilityState === 'visible' && poll();
        document.addEventListener('visibilitychange', wake);
        window.addEventListener('notifications:poll', wake);

        return () => { clearInterval(tick); document.removeEventListener('visibilitychange', wake); window.removeEventListener('notifications:poll', wake); };
    }, [user, poll]);

    return (
        <>
            {user && echoIsConfigured() && <Live id={user.id} onPush={poll} />}
            <PopupStack placement={placement} />
        </>
    );
}

function Live({ id, onPush }: { id: number; onPush: () => void }) {
    useEcho(`users.${id}`, 'NotificationPushed', onPush);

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
        a.method === 'post' ? router.post(a.url, a.data as Record<string, string>, { preserveScroll: true, preserveState: true }) : router.visit(a.url, { preserveScroll: true });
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
