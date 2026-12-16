import { useSyncExternalStore } from 'react';
import { chime } from '@/lib/chime';

export type PopupAction = { label: string; url: string; method: 'get' | 'post'; data: Record<string, unknown>; variant: 'primary' | 'ghost' };
export type NotificationItem = {
    id: string;
    event: string;
    subject: string | null;
    title: string;
    detail: string;
    tone: 'danger' | 'warning' | 'info' | 'success';
    icon: string;
    action: { label: string; url: string } | null;
    popup_actions: PopupAction[];
    sound: boolean;
    popup: boolean;
    in_bell: boolean;
    needs_action: boolean;
    read: boolean;
    created_at: string;
};
export type BellCounts = { unread: number; needs_action: number };

/** Server clock (Asia/Jakarta business) as the browser sees it: set from the shared prop, so grouping into Today / Earlier follows the outlet, not the device. */
export const zone = 'Asia/Jakarta';

// ---- popups: one stack shared by the page that notices an event first and the server-delivered copy ----
type Listener = () => void;
const make = <T>(initial: T) => {
    let value = initial;
    const listeners = new Set<Listener>();
    return {
        get: () => value,
        set: (v: T) => { value = v; listeners.forEach((l) => l()); },
        use: () => useSyncExternalStore((l) => { listeners.add(l); return () => listeners.delete(l); }, () => value),
    };
};

const popups = make<NotificationItem[]>([]);
export const usePopups = popups.use;
export const dismissPopup = (id: string) => popups.set(popups.get().filter((p) => p.id !== id));

const bell = make<BellCounts>({ unread: 0, needs_action: 0 });
export const useBellCounts = bell.use;
export const getBellCounts = bell.get;
export const setBellCounts = (c: BellCounts) => {
    const cur = bell.get();
    if (cur.unread !== c.unread || cur.needs_action !== c.needs_action) bell.set({ unread: c.unread, needs_action: c.needs_action });
};

/**
 * Events already shown on this device, so the page that saw the order change and the server's copy never both pop up. Only the events a
 * page announces itself are claimed by subject ("event:order:5"); every other one by its own id, so a second void on the same order, or an
 * item that sells out again after a restock, still shows.
 */
const shown = new Set<string>();
const BY_SUBJECT = ['qr_order_waiting', 'order_ready', 'new_order_to_cook'];
export const claim = (event: string, subject: string | null | undefined, id = ''): boolean => {
    const key = `${event}:${BY_SUBJECT.includes(event) ? (subject ?? id) : id}`;
    if (shown.has(key)) return false;
    shown.add(key);
    if (shown.size > 500) shown.delete(shown.values().next().value as string);

    return true;
};

/**
 * Where this tab's poll stands: the SERVER's time of the last answer and the ids already announced. It lives here, not in a component,
 * so navigating (a remount) neither skips items nor announces one twice; sessionStorage carries it over a full page load.
 * The device clock is never read.
 */
type Track = { user: number; cursor: string; seen: string[] };
const TRACK_KEY = 'maple:notifications-poll';
let track: Track | null = null;
export function pollTrack(user: number, serverNow?: string): Track {
    try { track ??= JSON.parse(sessionStorage.getItem(TRACK_KEY) ?? 'null'); } catch { track = null; }
    if (!track || track.user !== user) track = { user, cursor: serverNow ?? '1970-01-01T00:00:00Z', seen: [] };

    return track;
}
/** Take the server's `now` as the next cursor, a few seconds back: an item committed while the last answer was built still shows up; the seen ids drop repeats. */
export function advanceTrack(t: Track, serverNow: string, ids: string[]): void {
    t.cursor = new Date(Date.parse(serverNow) - 5000).toISOString();
    t.seen = [...t.seen, ...ids].slice(-200);
    try { sessionStorage.setItem(TRACK_KEY, JSON.stringify(t)); } catch { /* private mode: memory only */ }
}

/** Show the popup and/or play the sound of an item, once per event instance. */
export function announce(item: Pick<NotificationItem, 'id' | 'event' | 'subject' | 'sound' | 'popup'> & Partial<NotificationItem>): void {
    if (!claim(item.event, item.subject, item.id)) return;
    item.sound && chime();
    item.popup && popups.set([...popups.get(), item as NotificationItem].slice(-3));
}

/** Local copy of an event the page just noticed itself (POS: a QR order arrives). Same look as the server's, same claim. */
export const announceLocal = (item: Omit<NotificationItem, 'id' | 'created_at' | 'read' | 'in_bell' | 'needs_action' | 'action'>) =>
    announce({ ...item, id: `local-${item.event}-${item.subject}`, created_at: new Date().toISOString(), read: false, in_bell: false, needs_action: false, action: null });

export const time = (iso: string, withDay: boolean) =>
    new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', timeZone: zone, ...(withDay ? { weekday: 'short' } : {}) }).format(new Date(iso)).replace(',', '');
export const day = (d: Date) => new Intl.DateTimeFormat('en-CA', { timeZone: zone }).format(d);
