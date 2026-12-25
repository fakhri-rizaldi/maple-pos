import { Money } from '@/components/maple/money';
import { Badge } from '@/components/ui/badge';
import { lineRows } from '@/lib/bundles';
import type { BundleTag } from '@/lib/bundles';
import { cn } from '@/lib/utils';
import { timeOf } from '@/types/pos';

type Line = BundleTag & { name: string; qty: number; unit_price: number; discount_amount: number; options: { choice: string }[]; note: string | null; takeaway: boolean };
export type MyOrder = { id: number; number: string; status: string; created_at: string; lines: Line[]; total: number };

const LABEL: Record<string, [string, 'neutral' | 'warning' | 'success' | 'info']> = {
    waiting: ['Waiting', 'neutral'],
    pending: ['Accepted', 'neutral'],
    cooking: ['Cooking', 'warning'],
    ready: ['Ready', 'success'],
    served: ['Served', 'info'],
    picked_up: ['Served', 'info'],
};

/** Orders placed from this phone at this table today. Not the table's bill: anyone with the table's QR can order on it. */
export function MyOrders({ orders, pricesIncludeTax = false }: { orders: MyOrder[]; pricesIncludeTax?: boolean }) {
    if (orders.length === 0) return null;
    return (
        <section aria-label="My orders" className="flex flex-col gap-3 rounded-xl bg-card p-4 shadow-e1">
            <h2 className="text-h4">My orders</h2>
            {orders.map((o, i) => (
                <div key={o.id} className={cn('flex flex-col gap-1.5', i > 0 && 'border-t pt-3')}>
                    <div className="flex items-center justify-between gap-2 text-body-sm text-muted-foreground">
                        <span>{timeOf(o.created_at)} · Order {o.number}</span>
                        <Badge tone={LABEL[o.status]?.[1] ?? 'neutral'}>{LABEL[o.status]?.[0] ?? o.status}</Badge>
                    </div>
                    {lineRows(o.lines, (l) => l.qty * l.unit_price - l.discount_amount).map((r) => (
                        <div key={r.key} className={cn('flex justify-between gap-3 text-body', r.child && 'pl-5 text-subtle-foreground')}>
                            <p className="min-w-0">
                                {r.qty} × {r.name}
                                {!r.child && r.lines.every((l) => l.takeaway) && <Badge className="ml-2">Takeaway</Badge>}
                            </p>
                            {r.amount !== null && <Money amount={r.amount} />}
                        </div>
                    ))}
                    <div className="flex justify-between text-body-strong">
                        <span>Order total</span>
                        <Money amount={o.total} />
                    </div>
                </div>
            ))}
            <div className="flex justify-between border-t pt-3 text-body-strong">
                <span>Your total</span>
                <Money amount={orders.reduce((n, o) => n + o.total, 0)} />
            </div>
            <p className="text-body-sm text-muted-foreground">{pricesIncludeTax ? 'Tax included, before service. Pay at the cashier.' : 'Before tax and service. Pay at the cashier.'}</p>
        </section>
    );
}
