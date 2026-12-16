import { Head, router, usePoll } from '@inertiajs/react';
import { echoIsConfigured, useEcho } from '@laravel/echo-react';
import { CheckCircleIcon, QrIcon, ReceiptIcon } from '@/components/icons';
import { Volume2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { ItemSheet } from '@/components/item-sheet';
import type { CartLine, Category, Item } from '@/components/item-sheet';
import { IncomingOrders } from '@/components/pos/incoming-orders';
import { MenuGrid } from '@/components/pos/menu-grid';
import { OpenBills } from '@/components/pos/open-bills';
import { OrderSummary } from '@/components/pos/order-summary';
import { PickupDialog, type PaidTakeaway as JustPaid } from '@/components/pos/pickup-dialog';
import { PaymentDialog } from '@/components/pos/payment-dialog';
import { SplitDialog } from '@/components/pos/split-dialog';
import { ReadyToServe } from '@/components/pos/ready-to-serve';
import { Toast } from '@/components/maple/toast';
import { Badge } from '@/components/ui/badge';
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
    reject_reasons: string[];
    shift_open: boolean;
};
type Panel = 'incoming' | 'bills' | 'ready' | null;

/** Props that change while the cashier works; reloaded on every Echo event and, as a safety net, every few seconds. */
const LIVE = ['incoming', 'open_bills', 'ready', 'takeaways', 'sold_out_ids', 'disabled_choice_ids', 'shift_open', 'tables'];

export default function Pos({ categories, tables, sold_out_ids, disabled_choice_ids, incoming, open_bills, rates, ready, takeaways, reject_reasons, shift_open }: Props) {
    const [cart, setCart] = useState<CartLine[]>([]);
    const [picked, setPicked] = useState<Item | null>(null);
    const [panel, setPanel] = useState<Panel>(null);
    const [payingId, setPayingId] = useState<number | null>(null);
    const [justPaid, setJustPaid] = useState<JustPaid | null>(null);
    const paying = open_bills.find((b) => b.id === payingId);
    // A split keeps its last copy of the bill: the bill leaves open_bills the moment the last guest pays, and the dialog still shows the summary.
    const [splitting, setSplitting] = useState<OpenBill | null>(null);
    const splitBill = splitting && (open_bills.find((b) => b.id === splitting.id) ?? splitting);
    const photos = Object.fromEntries(categories.flatMap((c) => c.items).map((i) => [i.id, i.photo_url]));
    usePoll(5000, { only: LIVE }); // safety net for a dropped websocket; Echo events reload the same props at once

    // A toast and a chime when an order turns Ready; the first render only learns which orders already are.
    const known = useRef(new Set(ready.map((o) => o.id)));
    const [readyToast, setReadyToast] = useState<string | null>(null);
    const toastTimer = useRef<ReturnType<typeof setTimeout>>(undefined);
    useEffect(() => () => clearTimeout(toastTimer.current), []);
    useEffect(() => {
        const fresh = ready.filter((o) => !known.current.has(o.id));
        known.current = new Set(ready.map((o) => o.id));
        if (fresh.length === 0) return;
        const o = fresh[fresh.length - 1];
        chime();
        setReadyToast(`Ready · ${o.number} · ${o.type === 'dine_in' ? o.table : `Takeaway ${o.pickup_number ?? ''}`}`);
        // Not cleared on reload: a poll within 8 s must not leave the toast open for good.
        clearTimeout(toastTimer.current);
        toastTimer.current = setTimeout(() => setReadyToast(null), 8000);
    }, [ready]);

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
            <Button variant="outline" onClick={() => setPanel('bills')}><ReceiptIcon /> Open bills</Button>
            <Button variant="outline" onClick={() => setPanel('ready')}><CheckCircleIcon /> Ready</Button>
            <Badge appearance="solid" tone="success" size="md" aria-label={`${ready.length} ready`}>{ready.length}</Badge>
            <Button onClick={() => setPanel('incoming')}><QrIcon /> Incoming</Button>
            <Badge appearance="solid" tone="danger" size="md" aria-label={`${incoming.length} incoming`}>{incoming.length}</Badge>
        </>
    );

    return (
        <>
            <Head title="POS" />
            {echoIsConfigured() && <Live onOpen={setPanel} />}
            <div className="flex flex-1 flex-col gap-6 px-4 pb-4 md:-mt-1 md:px-0 md:pb-px lg:flex-row lg:items-start">
                <MenuGrid categories={menu} onAdd={add} toolbar={toolbar} />
                <OrderSummary cart={cart} onChange={setCart} tables={tables} rates={rates} shiftOpen={shift_open} onPay={setPayingId} />
            </div>

            {picked && <ItemSheet key={picked.id} item={picked} onClose={() => setPicked(null)} onAdd={(l) => { setCart([...cart, l]); setPicked(null); }} />}
            <IncomingOrders orders={incoming} reasons={reject_reasons} shiftOpen={shift_open} open={panel === 'incoming'} onOpenChange={(o) => setPanel(o ? 'incoming' : null)} />
            <OpenBills bills={open_bills} takeaways={takeaways} open={panel === 'bills'} onOpenChange={(o) => setPanel(o ? 'bills' : null)} onPay={(b) => { setPanel(null); b.split ? setSplitting(b) : setPayingId(b.id); }} />
            {paying && <PaymentDialog key={paying.id} bill={paying} rates={rates} onClose={() => setPayingId(null)} onPaidTakeaway={setJustPaid} onSplit={() => { setSplitting(paying); setPayingId(null); }} />}
            {splitBill && <SplitDialog key={splitBill.id} bill={splitBill} rates={rates} photos={photos} onClose={() => setSplitting(null)} />}
            {justPaid && <PickupDialog paid={justPaid} onClose={() => setJustPaid(null)} />}
            {readyToast && (
                <div className="fixed bottom-6 left-[calc(var(--sidebar-width)+42px)] z-40 max-md:left-4"><Toast tone="success">{readyToast}</Toast></div>
            )}
            <ReadyToServe orders={ready} open={panel === 'ready'} onOpenChange={(o) => setPanel(o ? 'ready' : null)} />
        </>
    );
}

type OrderEvent = Pick<OrderCard, 'id' | 'number' | 'status' | 'source' | 'type' | 'table' | 'pickup_number'> & { lines: { qty: number }[] };

/** Private 'cashier' channel: refresh the live props and pop up (with a chime) on a new QR order or an order turning Ready. */
function Live({ onOpen }: { onOpen: (panel: Panel) => void }) {
    useEcho<OrderEvent>('cashier', 'OrderUpdated', (e) => {
        router.reload({ only: LIVE });
        if (e.status === 'waiting' && e.source === 'qr') {
            chime();
            popup(`New QR order · ${e.table}`, `${e.lines.reduce((n, l) => n + l.qty, 0)} items · just now`, 'View', () => onOpen('incoming'));
        }
    });

    return null;
}

/** Cashier popup for a new QR order, in the page-32 style: icon tile, title, sound tag, one action. */
function popup(title: string, detail: string, action: string, onAction: () => void) {
    toast.custom(
        (id) => (
            <div className="flex w-[356px] items-start gap-3 rounded-xl border border-primary/50 bg-card p-3 shadow-e3" role="status">
                <span className="grid size-9 shrink-0 place-items-center rounded-lg bg-primary-soft text-primary"><QrIcon className="size-5" /></span>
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
