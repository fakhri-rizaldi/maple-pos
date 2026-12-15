/** Opname screens: shared labels and number formats. */
export const STATUS = {
    counting: ['In progress', 'info'],
    submitted: ['Waiting approval', 'warning'],
    posted: ['Posted', 'success'],
    cancelled: ['Cancelled', 'neutral'],
} as const;
export type OpnameStatus = keyof typeof STATUS;

export type OpnameHead = {
    id: number;
    number: string;
    title: string;
    scope: string;
    status: OpnameStatus;
    by: string;
    started_at: string;
    submitted_at: string | null;
    posted_at: string | null;
};

const ZONE = 'Asia/Jakarta';
export const qty = (n: number) => n.toLocaleString('id-ID', { maximumFractionDigits: 3 });
/** "+120" / "−2" with the design's real minus sign. */
export const signed = (n: number, f: (n: number) => string) => (n > 0 ? '+' : n < 0 ? '−' : '') + f(Math.abs(n));
export const clock = (iso: string) => new Date(iso).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', timeZone: ZONE });
const day = (iso: string, o: Intl.DateTimeFormatOptions) => new Date(iso).toLocaleDateString('en-GB', { timeZone: ZONE, ...o });
export const dayName = (iso: string) => day(iso, { weekday: 'short', day: 'numeric', month: 'short' }).replace(/^(\w+) /, '$1, ');
/** "Today, 14:05" or "Sat, 12 Dec · 21:30". */
export const when = (iso: string) => (new Date(iso).toLocaleDateString('en-CA', { timeZone: ZONE }) === new Date().toLocaleDateString('en-CA', { timeZone: ZONE }) ? `Today, ${clock(iso)}` : `${dayName(iso)} · ${clock(iso)}`);
