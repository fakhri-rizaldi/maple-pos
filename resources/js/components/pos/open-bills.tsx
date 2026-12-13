import { ChevronDownIcon, GridIcon } from '@/components/icons';
import { useState } from 'react';
import { EmptyState } from '@/components/maple/empty-state';
import { Money } from '@/components/maple/money';
import { VoidDialog } from '@/components/pos/void-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { cn } from '@/lib/utils';
import type { OpenBill, OrderCard } from '@/types/pos';
import { timeOf } from '@/types/pos';

const STATUS: Record<OrderCard['status'], string> = { waiting: 'Waiting', pending: 'Pending', cooking: 'Cooking', ready: 'Ready', served: 'Served', picked_up: 'Picked up' };

/** Dine-in tables with accepted orders and takeaways waiting for payment; open one to see its orders, void lines or pay. */
export function OpenBills({ bills, open, onOpenChange, onPay }: { bills: OpenBill[]; open: boolean; onOpenChange: (open: boolean) => void; onPay: (bill: OpenBill) => void }) {
    const [expanded, setExpanded] = useState<number | null>(null);
    const [voiding, setVoiding] = useState<OrderCard | null>(null);

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent className="w-full overflow-y-auto sm:max-w-md">
                <SheetHeader>
                    <SheetTitle>Open bills</SheetTitle>
                    <SheetDescription>{bills.length} open {bills.length === 1 ? 'bill' : 'bills'}</SheetDescription>
                </SheetHeader>
                <div className="flex flex-col gap-3 px-4 pb-4">
                    {bills.length === 0 && <EmptyState title="No open bills" description="A table gets a bill when its first order is accepted." />}
                    {bills.map((b) => (
                        <div key={b.id} className="rounded-xl border bg-card">
                            <div className="flex items-center gap-3 p-3">
                                <span className="grid size-9 place-items-center rounded-lg bg-primary-soft text-primary"><GridIcon className="size-5" /></span>
                                <button className="min-w-0 flex-1 text-left" aria-expanded={expanded === b.id} onClick={() => setExpanded(expanded === b.id ? null : b.id)}>
                                    <p className="flex items-center gap-2 text-body-strong">{b.table ?? 'Takeaway'} <Badge tone="primary">{b.type === 'takeaway' ? 'Unpaid' : 'Open bill'}</Badge><ChevronDownIcon className={cn('size-4 transition-transform', expanded === b.id && 'rotate-180')} /></p>
                                    <p className="text-body-sm text-muted-foreground">{b.guest_name} · {b.orders.length} {b.orders.length === 1 ? 'order' : 'orders'} · since {timeOf(b.opened_at)}</p>
                                </button>
                                <div className="flex flex-col items-end gap-1">
                                    <Money amount={b.total} className="text-body-strong" />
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
                                            {o.lines.map((l) => (
                                                <div key={l.id} className={cn('flex justify-between', l.paid && 'text-muted-foreground')}>
                                                    <span>{l.paid && <Badge tone="success">Paid</Badge>} {l.qty}x {l.name}{l.options.length > 0 && <span className="text-muted-foreground"> · {l.options.join(', ')}</span>}</span>
                                                    <Money amount={l.qty * l.unit_price} />
                                                </div>
                                            ))}
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    ))}
                </div>
                {voiding && <VoidDialog key={voiding.id} order={voiding} onClose={() => setVoiding(null)} />}
            </SheetContent>
        </Sheet>
    );
}
