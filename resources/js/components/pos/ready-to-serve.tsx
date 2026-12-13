import { useForm } from '@inertiajs/react';
import { BagIcon, BellIcon, CheckIcon, UsersIcon } from '@/components/icons';
import { useState } from 'react';
import { EmptyState } from '@/components/maple/empty-state';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Tabs } from '@/components/ui/tabs';
import type { OrderCard } from '@/types/pos';
import { placeOf, timeOf } from '@/types/pos';

/** Orders the kitchen marked Ready: serve dine-in at the table, hand takeaway over at the counter. */
export function ReadyToServe({ orders, open, onOpenChange }: { orders: OrderCard[]; open: boolean; onOpenChange: (open: boolean) => void }) {
    const [tab, setTab] = useState('all');
    const shown = orders.filter((o) => tab === 'all' || o.type === tab);
    const n = (t: string) => orders.filter((o) => o.type === t).length;

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent className="w-full overflow-y-auto sm:max-w-md">
                <SheetHeader>
                    <SheetTitle>Ready to serve</SheetTitle>
                    <SheetDescription>Marked Ready by the kitchen · serve or hand over</SheetDescription>
                </SheetHeader>
                <div className="flex flex-col gap-3 px-4 pb-4">
                    <Tabs label="Order type" value={tab} onValueChange={setTab}
                        items={[{ value: 'all', label: `All ${orders.length}` }, { value: 'dine_in', label: `Dine in ${n('dine_in')}` }, { value: 'takeaway', label: `Takeaway ${n('takeaway')}` }]} />
                    {shown.length === 0 && <EmptyState title="Nothing ready" description="Orders show up here when the kitchen marks them Ready." />}
                    {shown.map((o) => <ReadyCard key={o.id} order={o} />)}
                </div>
            </SheetContent>
        </Sheet>
    );
}

function ReadyCard({ order }: { order: OrderCard }) {
    const form = useForm({ to: order.type === 'dine_in' ? 'served' : 'picked_up' });
    const takeaway = order.type === 'takeaway';

    return (
        <div className="flex flex-col gap-3 rounded-xl border border-success/50 bg-card p-4">
            <div className="flex items-start gap-3">
                <span className="grid size-9 place-items-center rounded-lg bg-success-soft text-success">{takeaway ? <BagIcon className="size-5" /> : <UsersIcon className="size-5" />}</span>
                <div className="min-w-0 flex-1">
                    <p className="text-body-strong">{takeaway && order.pickup_number ? order.pickup_number : order.number}</p>
                    <p className="text-body-sm text-muted-foreground">{placeOf(order)}</p>
                </div>
                <div className="text-right">
                    <Badge tone="success">Ready</Badge>
                    <p className="text-caption text-muted-foreground">{timeOf(order.created_at)}</p>
                </div>
            </div>
            <ul className="text-body-sm">
                {order.lines.map((l) => <li key={l.id}>{l.qty}x {l.name}</li>)}
            </ul>
            {takeaway && (
                <p className="flex items-center gap-2 rounded-lg bg-primary-soft p-2 text-body-sm text-link">
                    <BellIcon className="size-4" /> Call "{order.pickup_number ? `${order.pickup_number}, ` : ''}{order.guest_name}" at the counter
                </p>
            )}
            {Object.values(form.errors).map((e) => <p key={e} role="alert" className="text-body-sm text-destructive">{e}</p>)}
            <Button loading={form.processing} onClick={() => form.post(`/orders/${order.id}/status`, { preserveScroll: true })}>
                {takeaway ? <><BagIcon /> Picked up</> : <><CheckIcon /> Mark as served</>}
            </Button>
        </div>
    );
}
