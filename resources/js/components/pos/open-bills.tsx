import { Link } from '@inertiajs/react';
import { BagIcon, ChevronDownIcon, QrIcon, ReceiptIcon } from '@/components/icons';
import { useState } from 'react';
import { EmptyState } from '@/components/maple/empty-state';
import { Money } from '@/components/maple/money';
import { SearchBar } from '@/components/maple/search-bar';
import { PosSheet } from '@/components/pos/pos-panel';
import { VoidDialog } from '@/components/pos/void-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { lineRows } from '@/lib/bundles';
import { cn } from '@/lib/utils';
import type { OpenBill, OrderCard, PaidTakeaway } from '@/types/pos';
import { timeOf } from '@/types/pos';

const STATUS: Record<OrderCard['status'], string> = { waiting: 'Waiting', pending: 'Pending', cooking: 'Cooking', ready: 'Ready', served: 'Served', picked_up: 'Picked up' };

/** Dine-in tables with accepted orders and takeaways waiting for payment; open one to see its orders, void lines or pay. Paid takeaways still in progress sit underneath. */
export function OpenBills({ bills, takeaways, open, onOpenChange, onPay }: { bills: OpenBill[]; takeaways: PaidTakeaway[]; open: boolean; onOpenChange: (open: boolean) => void; onPay: (bill: OpenBill) => void }) {
    const [expanded, setExpanded] = useState<number | null>(null);
    const [voiding, setVoiding] = useState<OrderCard | null>(null);
    const [query, setQuery] = useState('');
    const n = bills.length;
    const q = query.trim().toLowerCase();
    const shown = q ? bills.filter((b) => [b.guest_name, b.table, ...b.orders.map((o) => o.pickup_number)].some((v) => v?.toLowerCase().includes(q))) : bills;

    return (
        <PosSheet open={open} onOpenChange={onOpenChange} width={440} title="Open bills"
            subtitle={bills.every((b) => b.type === 'dine_in') ? `${n} ${n === 1 ? 'table' : 'tables'} with an open bill` : `${n} open ${n === 1 ? 'bill' : 'bills'}`}>
            {bills.length > 0 && <SearchBar value={query} onValueChange={setQuery} placeholder="Search name or table…" className="shrink-0" />}
            {bills.length === 0 && <EmptyState title="No open bills" description="A table gets a bill when its first order is accepted." />}
            {bills.length > 0 && shown.length === 0 && <EmptyState title="No open bills match" />}
            {shown.map((b) => (
                <div key={b.id} className="rounded-lg border bg-card">
                    <div className="flex items-center gap-3 p-3.5">
                        <span className="grid size-10 shrink-0 place-items-center rounded-full bg-info-soft text-info">{b.type === 'takeaway' ? <BagIcon size={20} /> : <QrIcon size={20} />}</span>
                        <button className="flex min-w-0 flex-1 flex-col gap-0.5 text-left" aria-expanded={expanded === b.id} onClick={() => setExpanded(expanded === b.id ? null : b.id)}>
                            <span className="flex items-center gap-2 text-body-strong">{b.table ?? 'Takeaway'} <Badge tone="info">{b.type === 'takeaway' ? 'Unpaid' : 'Open bill'}</Badge><ChevronDownIcon className={cn('size-4 transition-transform', expanded === b.id && 'rotate-180')} /></span>
                            <span className="text-caption text-muted-foreground">{b.guest_name} · {b.orders.length} {b.orders.length === 1 ? 'order' : 'orders'} · since {timeOf(b.opened_at)}</span>
                        </button>
                        <div className="flex flex-col items-end gap-1.5">
                            <Money amount={b.total} className="text-[13px] font-semibold" />
                            <Button size="sm" onClick={() => onPay(b)}>Pay</Button>
                        </div>
                    </div>
                    {expanded === b.id && (
                        <div className="flex flex-col gap-3 border-t p-3">
                            {b.orders.map((o) => (
                                <div key={o.id} className="flex flex-col gap-1 text-body-sm">
                                    <div className="flex items-center justify-between">
                                        <span className="text-body-strong">{o.number} <span className="font-normal text-muted-foreground">· {STATUS[o.status]}</span></span>
                                        <Button size="sm" variant="outline" onClick={() => setVoiding(o)}>Void</Button>
                                    </div>
                                    {lineRows(o.lines, (l) => l.qty * l.unit_price).map(({ line: l, ...r }) => (
                                        <div key={r.key} className={cn('flex justify-between', l?.paid && 'text-muted-foreground', r.child && 'pl-5')}>
                                            <span>{l?.paid && <Badge tone="success">Paid</Badge>} {r.qty}x {r.name}{!!l?.options.length && <span className="text-muted-foreground"> · {l.options.join(', ')}</span>}</span>
                                            {r.amount !== null && <Money amount={r.amount} />}
                                        </div>
                                    ))}
                                </div>
                            ))}
                        </div>
                    )}
                </div>
            ))}
            {takeaways.length > 0 && (
                <>
                    <h3 className="text-body-strong">Paid takeaways</h3>
                    <p className="-mt-3 text-caption text-muted-foreground">Today, not picked up yet · open the receipt to reprint or cancel (only while Pending)</p>
                    {takeaways.map((t) => (
                        <div key={t.payment_id} className="flex items-center gap-3 rounded-lg border bg-card p-3.5">
                            <div className="min-w-0 flex-1">
                                <p className="text-body-strong">{t.pickup_number} · {t.guest_name}</p>
                                <Money amount={t.total} className="text-caption text-muted-foreground" />
                            </div>
                            <Badge tone={t.status === 'ready' ? 'success' : 'neutral'} className="capitalize">{t.status}</Badge>
                            <Button size="sm" variant="outline" asChild>
                                <Link href={`/payments/${t.payment_id}/receipt`}><ReceiptIcon /> Receipt</Link>
                            </Button>
                        </div>
                    ))}
                </>
            )}
            {voiding && <VoidDialog key={voiding.id} order={voiding} onClose={() => setVoiding(null)} />}
        </PosSheet>
    );
}
