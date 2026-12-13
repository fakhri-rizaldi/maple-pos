import { BagIcon, ClockIcon, UsersIcon } from '@/components/icons';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
    lines: { id: number; name: string; qty: number; note: string | null; options: string[] }[];
};

const ACTION = { pending: ['Start', 'cooking'], cooking: ['Ready', 'ready'] } as const;

/** One kitchen ticket: order, where it goes, minutes waiting (red when late), lines with options and notes, one action button. */
export function KitchenTicket({ ticket, now, lateMinutes, highlight, busy, onAdvance }: {
    ticket: Ticket;
    now: number;
    lateMinutes: number;
    highlight?: boolean;
    busy?: boolean;
    onAdvance: (to: 'cooking' | 'ready') => void;
}) {
    const minutes = Math.max(0, Math.floor((now - new Date(ticket.since).getTime()) / 60_000));
    const late = ticket.status !== 'ready' && minutes >= lateMinutes;
    const action = ticket.status === 'ready' ? null : ACTION[ticket.status];
    const takeaway = ticket.type === 'takeaway';

    return (
        <article className={cn('flex flex-col gap-3 rounded-xl border bg-card p-4 shadow-e1', late && 'border-destructive', highlight && 'ring-3 ring-primary/50')}
            aria-label={`Order ${ticket.number}`}>
            <header className="flex items-start gap-3">
                <span className="grid size-9 place-items-center rounded-lg bg-secondary">{takeaway ? <BagIcon className="size-5" /> : <UsersIcon className="size-5" />}</span>
                <div className="min-w-0 flex-1">
                    <p className="text-body-strong">{ticket.number}</p>
                    <p className="truncate text-body-sm text-muted-foreground">{takeaway ? `Takeaway · ${ticket.guest_name}` : ticket.table}</p>
                </div>
                <div className="flex flex-col items-end gap-1">
                    {highlight && <Badge tone="primary">New</Badge>}
                    <span className={cn('flex items-center gap-1 text-body-sm', late ? 'font-semibold text-destructive' : 'text-muted-foreground')}>
                        <ClockIcon className="size-3.5" /> {minutes} min{late && ' · late'}
                    </span>
                </div>
            </header>
            <ul className="flex flex-col gap-2">
                {ticket.lines.map((l) => (
                    <li key={l.id} className="text-body">
                        <span className="text-body-strong">{l.qty}×</span> {l.name}
                        {l.options.length > 0 && <p className="text-body-sm text-muted-foreground">{l.options.join(' · ')}</p>}
                        {l.note && <p className="text-body-sm font-medium text-warning">Note: {l.note}</p>}
                    </li>
                ))}
            </ul>
            {action && <Button disabled={busy} onClick={() => onAdvance(action[1])}>{action[0]}</Button>}
        </article>
    );
}
