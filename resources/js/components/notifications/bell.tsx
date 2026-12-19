import { Link, usePage } from '@inertiajs/react';
import { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { ArrowRightIcon, BellIcon } from '@/components/icons';
import { Button } from '@/components/ui/button';
import { day, setBellCounts, time, useBellCounts, type NotificationItem } from '@/lib/notifications';
import { cn } from '@/lib/utils';
import { NotificationIcon, toneBox } from './parts';

const xsrf = () => ({ Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '') });

/**
 * The bell: a button with the unread count and a panel that follows the design (420 px, tabs, Today / Earlier, mark all read).
 * The panel is portalled and placed from the button's position, so the sidebar never clips it: beside the sidebar on desktop and tablet
 * (bottom-aligned with the button), under the phone header below 768 px. The list is fetched when it opens.
 */
export function NotificationBell({ className, label = 'Notifications' }: { className?: string; label?: string }) {
    const { unread } = useBellCounts();
    const [open, setOpen] = useState(false);
    const btn = useRef<HTMLButtonElement>(null);

    return (
        <>
            <button
                ref={btn}
                type="button"
                aria-label={unread ? `${label}, ${unread} unread` : label}
                aria-haspopup="true"
                aria-expanded={open}
                onClick={() => setOpen((o) => !o)}
                data-test="bell"
                className={cn('relative grid size-10 shrink-0 place-items-center rounded-full text-muted-foreground outline-hidden hover:bg-sidebar-accent hover:text-foreground focus-visible:ring-3 focus-visible:ring-ring/30', className)}
            >
                <BellIcon size={20} />
                {unread > 0 && (
                    <span className="absolute top-0 right-0 grid h-[18px] min-w-[18px] place-items-center rounded-full bg-destructive px-1 text-[11px] leading-none font-semibold text-primary-foreground" data-test="bell-count">
                        {unread > 99 ? '99+' : unread}
                    </span>
                )}
            </button>
            {open && <Panel anchor={btn} onClose={() => { setOpen(false); btn.current?.focus(); }} />}
        </>
    );
}

type Tab = 'all' | 'unread' | 'action';

function Panel({ anchor, onClose }: { anchor: React.RefObject<HTMLButtonElement | null>; onClose: () => void }) {
    const page = usePage().props;
    const counts = useBellCounts();
    const [items, setItems] = useState<NotificationItem[] | null>(null);
    const [tab, setTab] = useState<Tab>('all');
    const [pos, setPos] = useState<React.CSSProperties>({ visibility: 'hidden' });
    const ref = useRef<HTMLDivElement>(null);
    const clock = useRef({ offset: new Date(page.notifications?.now ?? Date.now()).getTime() - Date.now() });
    const can = page.auth.user.permissions.includes('settings.notifications');

    const load = useCallback(async () => {
        const res = await fetch('/notifications', { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
        if (!res.ok) return;
        const data = await res.json();
        setItems(data.items);
        setBellCounts(data);
    }, []);
    useEffect(() => {
        void load();
        window.addEventListener('notifications:changed', load);

        return () => window.removeEventListener('notifications:changed', load);
    }, [load]);

    // Place beside the button (desktop/tablet) or under the header (phone); always inside the viewport.
    useLayoutEffect(() => {
        const place = () => {
            const r = anchor.current?.getBoundingClientRect();
            if (!r) return;
            const vw = window.innerWidth;
            const vh = window.innerHeight;
            if (vw < 768) return setPos({ left: 8, right: 8, top: r.bottom + 8, maxHeight: vh - r.bottom - 16 });
            const left = Math.min(r.right + 12, vw - 420 - 8);
            setPos({ left, width: 420, bottom: Math.max(8, vh - r.bottom - 4), maxHeight: vh - 16 });
        };
        place();
        window.addEventListener('resize', place);

        return () => window.removeEventListener('resize', place);
    }, [anchor]);

    useEffect(() => {
        ref.current?.focus();
        const away = (e: PointerEvent) => !ref.current?.contains(e.target as Node) && !anchor.current?.contains(e.target as Node) && onClose();
        const esc = (e: KeyboardEvent) => e.key === 'Escape' && onClose();
        document.addEventListener('pointerdown', away);
        document.addEventListener('keydown', esc);

        return () => { document.removeEventListener('pointerdown', away); document.removeEventListener('keydown', esc); };
    }, [anchor, onClose]);

    const read = (id: string) => {
        setItems((l) => l?.map((i) => (i.id === id ? { ...i, read: true } : i)) ?? l);
        void fetch(`/notifications/${id}/read`, { method: 'POST', headers: xsrf(), credentials: 'same-origin' }).then((r) => r.json()).then(setBellCounts);
    };
    const readAll = () => {
        setItems((l) => l?.map((i) => ({ ...i, read: true })) ?? l);
        void fetch('/notifications/read-all', { method: 'POST', headers: xsrf(), credentials: 'same-origin' }).then((r) => r.json()).then(setBellCounts);
    };

    const shown = (items ?? []).filter((i) => tab === 'all' || (tab === 'unread' ? !i.read : i.needs_action));
    const today = day(new Date(Date.now() + clock.current.offset));
    const groups = [['Today', shown.filter((i) => day(new Date(i.created_at)) === today)], ['Earlier', shown.filter((i) => day(new Date(i.created_at)) !== today)]] as const;

    return createPortal(
        <div
            ref={ref}
            role="dialog"
            aria-label="Notifications"
            tabIndex={-1}
            style={pos}
            className="fixed z-50 flex w-[420px] max-w-[calc(100vw-16px)] flex-col overflow-hidden rounded-[20px] bg-card shadow-e4 outline-hidden"
            data-test="bell-panel"
        >
            <div className="flex items-center gap-2 px-4 pt-4 pb-3">
                <div className="flex min-w-0 flex-1 flex-col">
                    <h2 className="text-h4">Notifications</h2>
                    <span className="text-caption text-muted-foreground">{counts.unread ? `${counts.unread} unread` : 'All caught up'}</span>
                </div>
                <Button type="button" variant="ghost" size="sm" disabled={counts.unread === 0} onClick={readAll}>Mark all read</Button>
            </div>
            <div role="tablist" aria-label="Show" className="flex gap-1 px-4 pb-2">
                {([['all', 'All'], ['unread', `Unread ${counts.unread}`], ['action', `Needs action ${counts.needs_action}`]] as const).map(([v, label]) => (
                    <button key={v} type="button" role="tab" aria-selected={tab === v} onClick={() => setTab(v)}
                        className={cn('h-7 max-md:h-10 rounded-full px-3.5 text-body-sm font-medium outline-none focus-visible:ring-3 focus-visible:ring-ring/30', tab === v ? 'bg-card text-foreground shadow-e1' : 'text-muted-foreground hover:bg-neutral-100')}>
                        {label}
                    </button>
                ))}
            </div>
            <div className="min-h-0 flex-1 overflow-y-auto">
                {items === null && <p className="px-4 py-6 text-center text-caption text-muted-foreground">Loading…</p>}
                {items !== null && shown.length === 0 && <p className="px-4 py-8 text-center text-body text-muted-foreground">{tab === 'all' ? 'Nothing yet.' : tab === 'unread' ? 'Nothing unread.' : 'Nothing needs action.'}</p>}
                {groups.map(([name, list]) => list.length > 0 && (
                    <section key={name} aria-label={name}>
                        <h3 className="px-4 pt-2.5 pb-1 text-overline text-subtle-foreground">{name}</h3>
                        {list.map((i) => <Row key={i.id} item={i} earlier={name === 'Earlier'} onRead={() => !i.read && read(i.id)} onGo={onClose} />)}
                    </section>
                ))}
            </div>
            {can && (
                <div className="flex justify-center border-t border-border p-3">
                    <Button asChild variant="link" size="sm"><Link href="/settings?section=notifications" onClick={onClose}>Notification settings <ArrowRightIcon /></Link></Button>
                </div>
            )}
        </div>,
        document.body,
    );
}

function Row({ item, earlier, onRead, onGo }: { item: NotificationItem; earlier: boolean; onRead: () => void; onGo: () => void }) {
    return (
        <div className={cn('flex items-start gap-3 px-4 py-3', !item.read && 'bg-accent')} data-test="bell-item" data-unread={!item.read}>
            <span className={cn('grid size-8 shrink-0 place-items-center rounded-full', toneBox[item.tone])}><NotificationIcon name={item.icon} className="size-4" /></span>
            <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                <button type="button" onClick={onRead} className="self-start text-left text-body-strong text-foreground outline-hidden focus-visible:underline">{item.title}</button>
                <span className="text-caption text-muted-foreground">{[item.detail, time(item.created_at, earlier)].filter(Boolean).join(' · ')}</span>
                {item.action && (
                    <Button asChild variant="link" size="sm" className="self-start">
                        <Link href={item.action.url} onClick={() => { onRead(); onGo(); }}>{item.action.label} <ArrowRightIcon /></Link>
                    </Button>
                )}
            </div>
            {!item.read && <span className="mt-1 size-2 shrink-0 rounded-full bg-primary" aria-label="Unread" />}
        </div>
    );
}

