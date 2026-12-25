import { useForm } from '@inertiajs/react';
import { AlertIcon, CheckIcon, QrIcon } from '@/components/icons';
import { useState } from 'react';
import { EmptyState } from '@/components/maple/empty-state';
import { Money } from '@/components/maple/money';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { NoShift } from '@/components/pos/no-shift';
import { PosSheet } from '@/components/pos/pos-panel';
import { Tabs } from '@/components/ui/tabs';
import { lineRows } from '@/lib/bundles';
import { printKitchenTickets } from '@/lib/printer';
import { cn } from '@/lib/utils';
import type { OrderCard } from '@/types/pos';
import { timeOf } from '@/types/pos';

/** QR orders waiting for the cashier: Accept sends them to the kitchen (and takes stock), Reject needs a reason. */
export function IncomingOrders({ orders, reasons, shiftOpen, open, onOpenChange }: { orders: OrderCard[]; reasons: string[]; shiftOpen: boolean; open: boolean; onOpenChange: (open: boolean) => void }) {
    return (
        <PosSheet open={open} onOpenChange={onOpenChange} title="Incoming orders" subtitle="From table QR · accept to send to the kitchen">
            <Tabs label="Incoming orders" items={[{ value: 'new', label: `New ${orders.length}` }]} />
            {!shiftOpen && <NoShift />}
            {orders.length === 0 && <EmptyState title="No new orders" description="QR orders from tables show up here." />}
            {orders.map((o) => <IncomingCard key={o.id} order={o} reasons={reasons} shiftOpen={shiftOpen} />)}
        </PosSheet>
    );
}

function IncomingCard({ order, reasons, shiftOpen }: { order: OrderCard; reasons: string[]; shiftOpen: boolean }) {
    const form = useForm({ reason: '' });
    const [rejecting, setRejecting] = useState(false);
    const [choice, setChoice] = useState('');
    const count = order.lines.reduce((n, l) => n + l.qty, 0);

    return (
        <div className="flex flex-col gap-3 rounded-lg bg-card p-[17.5px] shadow-[inset_0_0_0_1.5px_var(--primary),var(--shadow-e1)]">
            <div className="flex items-center gap-3">
                <span className="grid size-10 shrink-0 place-items-center rounded-full bg-info-soft text-info"><QrIcon size={20} /></span>
                <div className="min-w-0 flex-1">
                    <p className="text-h4">{order.table}</p>
                    <p className="text-caption text-muted-foreground">{order.guest_name} · {order.new_table ? 'first order' : `open bill, ${order.bill_orders} ${order.bill_orders === 1 ? 'order' : 'orders'}`}</p>
                    {order.new_phone && <Badge tone="warning" className="h-auto min-h-[22px] whitespace-normal">New phone on {order.guest_name}&apos;s bill</Badge>}
                </div>
                <div className="flex flex-col items-end gap-1">
                    <Badge tone="primary">New</Badge>
                    <p className="text-caption text-muted-foreground">{timeOf(order.created_at)}</p>
                </div>
            </div>
            {order.new_table && (
                <p className="flex items-start gap-2 rounded-md bg-warning-soft px-3 py-2.5 text-body-sm text-warning">
                    <AlertIcon className="size-4 shrink-0" /> New table: no open bill yet. Check the guests are seated before you accept.
                </p>
            )}
            <ul className="flex flex-col gap-2 rounded-md bg-secondary p-3">
                {lineRows(order.lines, (l) => l.qty * l.unit_price - l.discount_amount).map(({ line, ...r }) => (
                    <li key={r.key} className={cn('flex items-start gap-2 text-body', r.child && 'pl-6')}>
                        <b className={cn('text-link', r.child ? 'font-normal' : 'text-body-strong')}>{r.qty}x</b>
                        <span className="min-w-0 flex-1">
                            {r.name}{!!line?.options.length && <span className="text-muted-foreground"> · {line.options.join(', ')}</span>}
                            {line?.note && <span className="block text-caption text-subtle-foreground">{line.note}</span>}
                        </span>
                        {r.amount !== null && <Money amount={r.amount} />}
                    </li>
                ))}
            </ul>
            <div className="flex items-center justify-between">
                <span className="text-body-strong">Total · {count} items</span>
                <Money amount={order.total} className="text-price" />
            </div>

            {Object.values(form.errors).map((e) => <p key={e} role="alert" className="text-body-sm text-destructive">{e}</p>)}
            {rejecting ? (
                <div className="flex flex-col gap-2">
                    <Select value={choice} onValueChange={(v) => { setChoice(v); form.setData('reason', v === 'Other' ? '' : v); }}>
                        <SelectTrigger aria-label="Reason"><SelectValue placeholder="Why reject?" /></SelectTrigger>
                        <SelectContent>{/* Parameters decide the list; Other always stays so the cashier can type a reason. */[...reasons.filter((r) => r !== 'Other'), 'Other'].map((r) => <SelectItem key={r} value={r}>{r}</SelectItem>)}</SelectContent>
                    </Select>
                    {choice === 'Other' && <Input aria-label="Other reason" placeholder="Reason" maxLength={200} value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} />}
                    <div className="grid grid-cols-2 gap-2.5">
                        <Button variant="outline" onClick={() => setRejecting(false)}>Back</Button>
                        <Button variant="destructive" disabled={!form.data.reason.trim()} loading={form.processing}
                            onClick={() => form.post(`/orders/${order.id}/reject`, { preserveScroll: true })}>Reject order</Button>
                    </div>
                </div>
            ) : (
                <div className="grid grid-cols-2 gap-2.5">
                    <Button variant="outline" onClick={() => setRejecting(true)}>Reject</Button>
                    <Button disabled={!shiftOpen} loading={form.processing} onClick={() => form.post(`/orders/${order.id}/accept`, { preserveScroll: true, onSuccess: (page) => void printKitchenTickets((page.flash.kitchen_orders as number[] | undefined) ?? []) })}><CheckIcon /> Accept</Button>
                </div>
            )}
        </div>
    );
}
