import { useForm } from '@inertiajs/react';
import { AlertIcon, CheckIcon, QrIcon } from '@/components/icons';
import { useState } from 'react';
import { EmptyState } from '@/components/maple/empty-state';
import { Money } from '@/components/maple/money';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import type { OrderCard } from '@/types/pos';
import { timeOf } from '@/types/pos';

const REASONS = ['Item sold out', 'Table is wrong', 'Duplicate order', 'Other'];

/** QR orders waiting for the cashier: Accept sends them to the kitchen (and takes stock), Reject needs a reason. */
export function IncomingOrders({ orders, open, onOpenChange }: { orders: OrderCard[]; open: boolean; onOpenChange: (open: boolean) => void }) {
    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent className="w-full overflow-y-auto sm:max-w-md">
                <SheetHeader>
                    <SheetTitle>Incoming orders</SheetTitle>
                    <SheetDescription>From table QR · accept to send to the kitchen</SheetDescription>
                </SheetHeader>
                <div className="flex flex-col gap-3 px-4 pb-4">
                    {orders.length === 0 && <EmptyState title="No new orders" description="QR orders from tables show up here." />}
                    {orders.map((o) => <IncomingCard key={o.id} order={o} />)}
                </div>
            </SheetContent>
        </Sheet>
    );
}

function IncomingCard({ order }: { order: OrderCard }) {
    const form = useForm({ reason: '' });
    const [rejecting, setRejecting] = useState(false);
    const [choice, setChoice] = useState('');
    const count = order.lines.reduce((n, l) => n + l.qty, 0);

    return (
        <div className="flex flex-col gap-3 rounded-xl border border-primary/40 bg-card p-4">
            <div className="flex items-start gap-3">
                <span className="grid size-9 place-items-center rounded-lg bg-primary-soft text-primary"><QrIcon className="size-5" /></span>
                <div className="min-w-0 flex-1">
                    <p className="text-body-strong">{order.table}</p>
                    <p className="text-body-sm text-muted-foreground">{order.guest_name} · {order.new_table ? 'first order' : 'open bill'}</p>
                </div>
                <div className="text-right">
                    <Badge tone="primary">New</Badge>
                    <p className="text-caption text-muted-foreground">{timeOf(order.created_at)}</p>
                </div>
            </div>
            {order.new_table && (
                <p className="flex gap-2 rounded-lg bg-warning-soft p-2 text-body-sm text-warning">
                    <AlertIcon className="size-4 shrink-0" /> New table: no open bill yet. Check the guests are seated before you accept.
                </p>
            )}
            <ul className="flex flex-col gap-1 rounded-lg bg-secondary/60 p-3 text-body-sm">
                {order.lines.map((l) => (
                    <li key={l.id} className="flex justify-between gap-2">
                        <span><b>{l.qty}x</b> {l.name}{l.options.length > 0 && <span className="text-muted-foreground"> · {l.options.join(', ')}</span>}{l.note && <span className="block text-muted-foreground">Note: {l.note}</span>}</span>
                        <Money amount={l.qty * l.unit_price} />
                    </li>
                ))}
            </ul>
            <div className="flex justify-between text-body-strong">
                <span>Total · {count} items</span>
                <Money amount={order.total} />
            </div>

            {Object.values(form.errors).map((e) => <p key={e} role="alert" className="text-body-sm text-destructive">{e}</p>)}
            {rejecting ? (
                <div className="flex flex-col gap-2">
                    <Select value={choice} onValueChange={(v) => { setChoice(v); form.setData('reason', v === 'Other' ? '' : v); }}>
                        <SelectTrigger aria-label="Reason"><SelectValue placeholder="Why reject?" /></SelectTrigger>
                        <SelectContent>{REASONS.map((r) => <SelectItem key={r} value={r}>{r}</SelectItem>)}</SelectContent>
                    </Select>
                    {choice === 'Other' && <Input aria-label="Other reason" placeholder="Reason" maxLength={200} value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} />}
                    <div className="grid grid-cols-2 gap-2">
                        <Button variant="outline" onClick={() => setRejecting(false)}>Back</Button>
                        <Button variant="destructive" disabled={!form.data.reason.trim()} loading={form.processing}
                            onClick={() => form.post(`/orders/${order.id}/reject`, { preserveScroll: true })}>Reject order</Button>
                    </div>
                </div>
            ) : (
                <div className="grid grid-cols-2 gap-2">
                    <Button variant="outline" onClick={() => setRejecting(true)}>Reject</Button>
                    <Button loading={form.processing} onClick={() => form.post(`/orders/${order.id}/accept`, { preserveScroll: true })}><CheckIcon /> Accept</Button>
                </div>
            )}
        </div>
    );
}
