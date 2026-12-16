import { useForm } from '@inertiajs/react';
import { BagIcon, BellIcon, CheckIcon, UsersIcon } from '@/components/icons';
import { useState } from 'react';
import { EmptyState } from '@/components/maple/empty-state';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { PosSheet } from '@/components/pos/pos-panel';
import { Tabs } from '@/components/ui/tabs';
import { lineRows } from '@/lib/bundles';
import { cn } from '@/lib/utils';
import type { OrderCard } from '@/types/pos';
import { placeOf, timeOf } from '@/types/pos';

/** Orders the kitchen marked Ready: serve dine-in at the table, hand takeaway over at the counter. */
export function ReadyToServe({ orders, open, onOpenChange }: { orders: OrderCard[]; open: boolean; onOpenChange: (open: boolean) => void }) {
    const [tab, setTab] = useState('all');
    const shown = orders.filter((o) => tab === 'all' || o.type === tab);
    const n = (t: string) => orders.filter((o) => o.type === t).length;

    return (
        <PosSheet open={open} onOpenChange={onOpenChange} title="Ready to serve" subtitle="Marked Ready by the kitchen · serve or hand over">
            <Tabs label="Order type" value={tab} onValueChange={setTab}
                items={[{ value: 'all', label: `All ${orders.length}` }, { value: 'dine_in', label: `Dine in ${n('dine_in')}` }, { value: 'takeaway', label: `Takeaway ${n('takeaway')}` }]} />
            {shown.length === 0 && <EmptyState title="Nothing ready" description="Orders show up here when the kitchen marks them Ready." />}
            {shown.map((o) => <ReadyCard key={o.id} order={o} />)}
        </PosSheet>
    );
}

function ReadyCard({ order }: { order: OrderCard }) {
    const form = useForm({ to: order.type === 'dine_in' ? 'served' : 'picked_up' });
    const takeaway = order.type === 'takeaway';

    return (
        <div className="flex flex-col gap-3 rounded-lg bg-card p-[17.5px] shadow-[inset_0_0_0_1.5px_var(--success),var(--shadow-e1)]">
            <div className="flex items-center gap-3">
                <span className={`grid size-10 shrink-0 place-items-center rounded-full ${takeaway ? 'bg-primary-soft text-primary' : 'bg-success-soft text-success'}`}>{takeaway ? <BagIcon size={20} /> : <UsersIcon size={20} />}</span>
                <div className="min-w-0 flex-1">
                    <p className={`text-h4 ${takeaway ? 'text-link' : ''}`}>{takeaway && order.pickup_number ? order.pickup_number : order.number}</p>
                    <p className="text-body-strong text-subtle-foreground">{placeOf(order)}</p>
                </div>
                <div className="flex flex-col items-end gap-1">
                    <Badge tone="success">Ready</Badge>
                    <p className="text-caption text-muted-foreground">{timeOf(order.created_at)}</p>
                </div>
            </div>
            <ul className="text-body">
                {lineRows(order.lines, () => 0).map((r) => <li key={r.key} className={cn('whitespace-pre', r.child && 'pl-6 text-subtle-foreground')}>{r.qty}x  {r.name}</li>)}
            </ul>
            {takeaway && (
                <p className="flex items-center gap-2 rounded-md bg-primary-soft px-3 py-2 text-body-sm text-accent-foreground">
                    <BellIcon className="size-4 text-primary" /> Call "{order.pickup_number ? `${order.pickup_number}, ` : ''}{order.guest_name}" at the counter
                </p>
            )}
            {Object.values(form.errors).map((e) => <p key={e} role="alert" className="text-body-sm text-destructive">{e}</p>)}
            <Button loading={form.processing} onClick={() => form.post(`/orders/${order.id}/status`, { preserveScroll: true })}>
                {takeaway ? <><BagIcon /> Picked up</> : <><CheckIcon /> Mark as served</>}
            </Button>
        </div>
    );
}
