import { Head, router, usePage } from '@inertiajs/react';
import { CheckIcon } from '@/components/icons';
import { useEffect, useState } from 'react';
import { MyOrders } from '@/components/guest/my-orders';
import type { MyOrder } from '@/components/guest/my-orders';
import { Money } from '@/components/maple/money';
import { Button } from '@/components/ui/button';
import { lineRows } from '@/lib/bundles';
import type { BundleTag } from '@/lib/bundles';
import { cn } from '@/lib/utils';

type Line = BundleTag & { name: string; qty: number; unit_price: number; discount_amount: number; options: { choice: string }[]; note: string | null };
type Order = { id: number; number: string; status: string; reject_reason: string | null; feedback_url: string | null; bill_closed: boolean; lines: Line[] };

const STEPS = [
    ['waiting', 'Waiting', 'Sent to the cashier, waiting to be accepted'],
    ['pending', 'Accepted', 'The kitchen has your order'],
    ['cooking', 'Cooking', 'Being prepared now'],
    ['ready', 'Ready', 'Ready, a server is bringing it'],
    ['served', 'Served', 'Enjoy!'],
] as const;
const FINAL = ['served', 'picked_up', 'rejected', 'voided'];

export default function Status({ order, my_orders, prices_include_tax }: { order: Order; my_orders: MyOrder[]; prices_include_tax?: boolean }) {
    const token = usePage().url.split('/')[2];
    const [gone, setGone] = useState(false);
    const final = FINAL.includes(order.status);
    // A served order stays on screen until the bill is paid, which is when "Rate your food" appears.
    const done = ['rejected', 'voided'].includes(order.status) || !!order.feedback_url;

    // Guests poll every 10 s (no websocket for guests). A 404 means the QR token changed or the table closed: stop for good.
    useEffect(() => {
        if (done || gone) return;
        const onHttpException = (r: { status: number }) => (r.status === 404 ? (setGone(true), false) : undefined);
        const id = setInterval(() => document.visibilityState === 'visible' && router.reload({ only: ['order', 'my_orders', 'prices_include_tax'], onHttpException }), 10_000);
        return () => clearInterval(id);
    }, [done, gone]);

    if (gone) {
        return (
            <div role="alert" className="m-4 rounded-xl bg-warning-soft p-4 text-body-strong text-warning">
                This table's QR code changed. Please ask the staff.
            </div>
        );
    }

    const at = STEPS.findIndex(([s]) => s === order.status);
    return (
        <>
            <Head title={`Order ${order.number}`} />
            <div className="flex flex-col gap-4 p-4 pb-8">
                <div>
                    <h1 className="text-h3">Order {order.number}</h1>
                    <p className="text-body text-muted-foreground">This page updates by itself.</p>
                </div>

                {order.status === 'rejected' || order.status === 'voided' ? (
                    <div role="alert" className="rounded-xl bg-destructive/10 p-4 text-destructive">
                        <p className="text-body-strong">{order.status === 'rejected' ? 'Sorry, we could not take this order' : 'This order was cancelled'}</p>
                        {order.reject_reason && <p className="text-body">{order.reject_reason}</p>}
                    </div>
                ) : (
                    <ol className="flex flex-col gap-3 rounded-xl bg-card p-4 shadow-e1" aria-label="Order progress">
                        {STEPS.map(([s, label, hint], i) => (
                            <li key={s} aria-current={i === at ? 'step' : undefined} className={cn('flex items-center gap-3', i > at && 'opacity-40')}>
                                <span className={cn('flex size-6 items-center justify-center rounded-full text-caption', i <= at ? 'bg-primary text-primary-foreground' : 'bg-secondary')}>
                                    {i < at || (i === at && final) ? <CheckIcon className="size-3.5" /> : i + 1}
                                </span>
                                <span>
                                    <span className="block text-body-strong">{label}</span>
                                    {i === at && <span className="block text-body-sm text-muted-foreground">{hint}</span>}
                                </span>
                            </li>
                        ))}
                    </ol>
                )}

                <div className="flex flex-col gap-2 rounded-xl bg-card p-4 shadow-e1">
                    {lineRows(order.lines, (l) => l.qty * l.unit_price - l.discount_amount).map((r) => (
                        <div key={r.key} className={cn('flex justify-between gap-3 text-body', r.child && 'pl-5 text-subtle-foreground')}>
                            <div className="min-w-0">
                                <p>{r.qty} × {r.name}</p>
                                {!!r.line?.options.length && <p className="text-body-sm text-muted-foreground">{r.line.options.map((o) => o.choice).join(', ')}</p>}
                                {r.line?.note && <p className="text-body-sm text-muted-foreground">Note: {r.line.note}</p>}
                            </div>
                            {r.amount !== null && <Money amount={r.amount} />}
                        </div>
                    ))}
                </div>

                <MyOrders orders={my_orders} pricesIncludeTax={prices_include_tax} />
                {order.feedback_url && <Button asChild><a href={order.feedback_url}>Rate your food</a></Button>}
                {!order.bill_closed && <Button variant="ghost" onClick={() => router.visit(`/t/${token}`)}>Order more</Button>}
            </div>
        </>
    );
}
