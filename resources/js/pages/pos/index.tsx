import { Head, router } from '@inertiajs/react';
import { echoIsConfigured, useEcho } from '@laravel/echo-react';
import { BagIcon, CheckCircleIcon, GridIcon, QrIcon } from '@/components/icons';
import { Volume2 } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { ItemSheet } from '@/components/item-sheet';
import type { CartLine, Category, Item } from '@/components/item-sheet';
import { IncomingOrders } from '@/components/pos/incoming-orders';
import { MenuGrid } from '@/components/pos/menu-grid';
import { OpenBills } from '@/components/pos/open-bills';
import { OrderSummary } from '@/components/pos/order-summary';
import { PaidTakeaways } from '@/components/pos/paid-takeaways';
import { PaymentDialog } from '@/components/pos/payment-dialog';
import { ReadyToServe } from '@/components/pos/ready-to-serve';
import { Button } from '@/components/ui/button';
import { chime } from '@/lib/chime';
import { cn } from '@/lib/utils';
import type { OpenBill, OrderCard, PaidTakeaway, PosTable, Rates } from '@/types/pos';

type Props = {
    categories: Category[];
    tables: PosTable[];
    sold_out_ids: number[];
    disabled_choice_ids: number[];
    incoming: OrderCard[];
    open_bills: OpenBill[];
    rates: Rates;
    ready: OrderCard[];
    takeaways: PaidTakeaway[];
};
type Panel = 'incoming' | 'bills' | 'ready' | 'takeaways' | null;

export default function Pos({ categories, tables, sold_out_ids, disabled_choice_ids, incoming, open_bills, rates, ready, takeaways }: Props) {
    const [cart, setCart] = useState<CartLine[]>([]);
    const [picked, setPicked] = useState<Item | null>(null);
    const [panel, setPanel] = useState<Panel>(null);
    const [payingId, setPayingId] = useState<number | null>(null);
    const paying = open_bills.find((b) => b.id === payingId);

    // Live availability is merged in here so the grid and option sheet share one shape with the guest menu.
    const menu = categories.map((c) => ({
        ...c,
        items: c.items.map((i) => ({
            ...i,
            sold_out: sold_out_ids.includes(i.id),
            option_groups: i.option_groups.map((g) => ({ ...g, choices: g.choices.map((ch) => ({ ...ch, disabled: disabled_choice_ids.includes(ch.id) })) })),
        })),
    }));

    const add = (item: Item) => {
        if (item.option_groups.length > 0) return setPicked(item);
        const i = cart.findIndex((l) => l.item.id === item.id && l.choiceIds.length === 0 && !l.note);
        setCart(i < 0 ? [...cart, { item, choiceIds: [], note: '', qty: 1 }] : cart.map((l, j) => (j === i ? { ...l, qty: l.qty + 1 } : l)));
    };

    const toolbar = (
        <>
            <Button variant="outline" onClick={() => setPanel('bills')}><GridIcon /> Open bills</Button>
            <Button variant="outline" onClick={() => setPanel('takeaways')}><BagIcon /> Takeaway</Button>
            <Button variant="outline" onClick={() => setPanel('ready')}>
                <CheckCircleIcon /> Ready <Count n={ready.length} className="bg-success-700" />
            </Button>
            <Button onClick={() => setPanel('incoming')}>
                <QrIcon /> Incoming <Count n={incoming.length} className="bg-card text-link" />
            </Button>
        </>
    );

    return (
        <>
            <Head title="POS" />
            {echoIsConfigured() && <Live onOpen={setPanel} />}
            <div className="flex flex-col gap-4 p-4 md:p-6 lg:flex-row lg:items-start">
                <MenuGrid categories={menu} onAdd={add} toolbar={toolbar} />
                <OrderSummary cart={cart} onChange={setCart} tables={tables} onPay={setPayingId} />
            </div>

            {picked && <ItemSheet key={picked.id} item={picked} onClose={() => setPicked(null)} onAdd={(l) => { setCart([...cart, l]); setPicked(null); }} />}
            <IncomingOrders orders={incoming} open={panel === 'incoming'} onOpenChange={(o) => setPanel(o ? 'incoming' : null)} />
            <OpenBills bills={open_bills} open={panel === 'bills'} onOpenChange={(o) => setPanel(o ? 'bills' : null)} onPay={(b) => { setPanel(null); setPayingId(b.id); }} />
            {paying && <PaymentDialog key={paying.id} bill={paying} rates={rates} onClose={() => setPayingId(null)} />}
            <PaidTakeaways takeaways={takeaways} open={panel === 'takeaways'} onOpenChange={(o) => setPanel(o ? 'takeaways' : null)} />
            <ReadyToServe orders={ready} open={panel === 'ready'} onOpenChange={(o) => setPanel(o ? 'ready' : null)} />
        </>
    );
}

function Count({ n, className }: { n: number; className?: string }) {
    return <span className={cn('grid min-w-5 place-items-center rounded-full px-1.5 text-caption font-semibold text-primary-foreground', className)}>{n}</span>;
}

type OrderEvent = Pick<OrderCard, 'id' | 'number' | 'status' | 'source' | 'type' | 'table' | 'pickup_number'> & { lines: { qty: number }[] };

/** Private 'cashier' channel: refresh the live props and pop up (with a chime) on a new QR order or an order turning Ready. */
function Live({ onOpen }: { onOpen: (panel: Panel) => void }) {
    useEcho<OrderEvent>('cashier', 'OrderUpdated', (e) => {
        router.reload({ only: ['incoming', 'open_bills', 'ready', 'takeaways', 'sold_out_ids', 'disabled_choice_ids'] });
        if (e.status === 'waiting' && e.source === 'qr') {
            chime();
            popup('qr', `New QR order · ${e.table}`, `${e.lines.reduce((n, l) => n + l.qty, 0)} items · just now`, 'View', () => onOpen('incoming'));
        } else if (e.status === 'ready') {
            chime();
            popup('ready', `Ready to serve · ${e.number}`, e.type === 'dine_in' ? (e.table ?? '') : `Takeaway ${e.pickup_number ?? ''}`, e.type === 'dine_in' ? 'Mark served' : 'Picked up', () =>
                router.post(`/orders/${e.id}/status`, { to: e.type === 'dine_in' ? 'served' : 'picked_up' }, { preserveScroll: true }));
        }
    });

    return null;
}

/** Cashier popup in the page-32 style: icon tile, title, sound tag, one action. */
function popup(kind: 'qr' | 'ready', title: string, detail: string, action: string, onAction: () => void) {
    toast.custom(
        (id) => (
            <div className={cn('flex w-[356px] items-start gap-3 rounded-xl border bg-card p-3 shadow-e3', kind === 'qr' ? 'border-primary/50' : 'border-success/50')} role="status">
                <span className={cn('grid size-9 shrink-0 place-items-center rounded-lg', kind === 'qr' ? 'bg-primary-soft text-primary' : 'bg-success-soft text-success')}>
                    {kind === 'qr' ? <QrIcon className="size-5" /> : <CheckCircleIcon className="size-5" />}
                </span>
                <div className="min-w-0 flex-1">
                    <p className="flex items-center justify-between gap-2 text-body-strong">
                        <span className="truncate">{title}</span>
                        <span className="flex items-center gap-1 text-caption font-normal text-muted-foreground"><Volume2 className="size-3" /> sound</span>
                    </p>
                    <p className="truncate text-body-sm text-muted-foreground">{detail}</p>
                    <div className="mt-2 flex justify-end gap-2">
                        <Button size="sm" variant="ghost" onClick={() => toast.dismiss(id)}>Dismiss</Button>
                        <Button size="sm" onClick={() => { onAction(); toast.dismiss(id); }}>{action}</Button>
                    </div>
                </div>
            </div>
        ),
        { duration: 15000 },
    );
}
