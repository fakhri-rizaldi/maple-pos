import { CheckCircleIcon, CheckIcon, ClockIcon, EditIcon, FlameIcon } from '@/components/icons';
import { Button } from '@/components/ui/button';
import { lineRows } from '@/lib/bundles';
import type { BundleTag } from '@/lib/bundles';
import { cn } from '@/lib/utils';

export type Ticket = {
    id: number;
    number: string;
    status: 'pending' | 'cooking' | 'ready';
    type: 'dine_in' | 'takeaway';
    table: string | null;
    guest_name: string;
    pickup_number: string | null;
    since: string;
    late: boolean;
    lines: (BundleTag & { takeaway?: boolean; id: number; name: string; qty: number; note: string | null; options: string[] })[];
};

const ACTION = { pending: { label: 'Start', to: 'cooking', icon: FlameIcon }, cooking: { label: 'Ready', to: 'ready', icon: CheckIcon } } as const;
const BAR = { pending: 'bg-warning-400', cooking: 'bg-primary', ready: 'bg-success' };

/** What the cook calls the order: the pickup number for takeaway, the order number for dine in. */
export const ticketId = (t: Ticket) => (t.type === 'takeaway' ? (t.pickup_number ?? t.number) : t.number);
/** Where it goes. */
export const ticketWhere = (t: Ticket) => (t.type === 'takeaway' ? `Takeaway · ${t.guest_name}` : (t.table ?? ''));

const TakeawayBadge = () => <span className="ml-2 rounded-md bg-warning-soft px-1.5 py-0.5 align-middle text-caption font-semibold text-warning">TAKEAWAY</span>;

/** One kitchen ticket: status bar, order and destination, minutes:seconds waiting (red when late), lines with options, notes, and one action (or the ready note). */
export function KitchenTicket({ ticket, now, lateMinutes, highlight, busy, onAdvance }: {
    ticket: Ticket;
    now: number;
    lateMinutes: number;
    highlight?: boolean;
    busy?: boolean;
    onAdvance: (to: 'cooking' | 'ready') => void;
}) {
    const seconds = Math.max(0, Math.floor((now - new Date(ticket.since).getTime()) / 1000));
    const late = ticket.status !== 'ready' && seconds >= lateMinutes * 60;
    const action = ticket.status === 'ready' ? null : ACTION[ticket.status];
    const notes = ticket.lines.filter((l) => l.note);

    return (
        <article className={cn('flex shrink-0 flex-col overflow-hidden rounded-2xl border bg-card shadow-e1', late && 'border-2 border-destructive', highlight && 'border-0 ring-3 ring-primary')}
            aria-label={`Order ${ticket.number}`}>
            <div className={cn('h-1.5 shrink-0', BAR[ticket.status])} />
            <div className="flex flex-col gap-3 p-4">
                <header className="flex items-start gap-2.5">
                    <div className="min-w-0 flex-1">
                        <p className="text-h3">{ticketId(ticket)}</p>
                        <p className="truncate text-body-strong text-link">{ticketWhere(ticket)}</p>
                    </div>
                    <span className={cn('flex items-center gap-1.5 rounded-full py-1 pr-2.5 pl-2 text-[14px] font-semibold', late ? 'bg-error-100 text-destructive' : 'bg-secondary text-subtle-foreground')}>
                        <ClockIcon size={16} />
                        {String(Math.floor(seconds / 60)).padStart(2, '0')}:{String(seconds % 60).padStart(2, '0')}
                        {late && <span className="sr-only">late</span>}
                    </span>
                </header>
                <ul className="flex flex-col text-[16px] leading-[26px] font-medium">
                    {lineRows(ticket.lines, () => 0).map(({ line: l, ...r }) => l ? (
                        <li key={r.key} className={cn(r.child && 'border-l-2 border-maple-200 pl-2.5')}>
                            <span className="whitespace-pre">{r.qty}x  {r.name}</span>
                            {l.takeaway && !r.child && <TakeawayBadge />}
                            {l.options.length > 0 && <p className="text-body-sm leading-5 text-muted-foreground">{l.options.join(' · ')}</p>}
                        </li>
                    ) : (
                        <li key={r.key} className="mt-1 text-caption text-muted-foreground">{r.name}{r.lines.some((x) => x.takeaway) && <TakeawayBadge />}</li>
                    ))}
                </ul>
                {notes.map((l) => (
                    <p key={l.id} className="flex items-start gap-2 rounded-lg bg-warning-soft px-2.5 py-2 text-body-strong text-warning"><EditIcon size={14} className="mt-[3px] shrink-0" /> {l.note}</p>
                ))}
                {action && <Button size="lg" disabled={busy} onClick={() => onAdvance(action.to)}><action.icon /> {action.label}</Button>}
                {ticket.status === 'ready' && (
                    <p className="flex items-center justify-center gap-2 rounded-xl bg-success-soft p-3 text-body-strong text-success">
                        <CheckCircleIcon size={16} /> {ticket.type === 'takeaway' ? 'Ready · waiting for pickup' : 'Ready · waiting to be served'}
                    </p>
                )}
            </div>
        </article>
    );
}
