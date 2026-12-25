import { Head, router, usePage, usePoll } from '@inertiajs/react';
import { echoIsConfigured, useEcho } from '@laravel/echo-react';
import { CheckCircleIcon, QrIcon, ReceiptIcon, XIcon } from '@/components/icons';
import { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { toast } from 'sonner';
import { BundleSheet } from '@/components/bundle-sheet';
import { ItemSheet, addLine } from '@/components/item-sheet';
import type { CartLine, Category, Item } from '@/components/item-sheet';
import { IncomingOrders } from '@/components/pos/incoming-orders';
import { MenuGrid } from '@/components/pos/menu-grid';
import { OpenBills } from '@/components/pos/open-bills';
import { NoShift } from '@/components/pos/no-shift';
import { useSidebar } from '@/components/ui/sidebar';
import { OrderBar } from '@/components/pos/order-bar';
import { OrderSummary } from '@/components/pos/order-summary';
import { Sheet, SheetClose, SheetContent, SheetTitle } from '@/components/ui/sheet';
import { useMedia, useWide } from '@/hooks/use-wide';
import { ConfirmUnserved, unserved } from '@/components/pos/confirm-unserved';
import { PickupDialog, type PaidTakeaway as JustPaid } from '@/components/pos/pickup-dialog';
import { PaymentDialog } from '@/components/pos/payment-dialog';
import { SplitDialog } from '@/components/pos/split-dialog';
import { ReadyToServe } from '@/components/pos/ready-to-serve';
import { ClockInDialog } from '@/components/maple/clock-in-dialog';
import { Toast } from '@/components/maple/toast';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { bundleCategory, isPlain } from '@/lib/bundles';
import type { Bundle } from '@/lib/bundles';
import type { Promo } from '@/lib/money';
import { chime } from '@/lib/chime';
import { headers } from '@/lib/printer';
import { announceLocal, claim } from '@/lib/notifications';
import { cn } from '@/lib/utils';
import { isPaid } from '@/types/pos';
import type { OpenBill, OrderCard, PaidTakeaway, PosTable, Rates } from '@/types/pos';

type Props = {
    favourite_ids: number[];
    ratings: Record<number, { avg: number; count: number }>;
    categories: Category[];
    bundles: Bundle[];
    promos: Record<number, Promo[]>;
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
const LIVE = ['bundles', 'promos', 'incoming', 'open_bills', 'ready', 'takeaways', 'sold_out_ids', 'disabled_choice_ids', 'shift_open', 'tables', 'rates'];

export default function Pos({ favourite_ids, ratings, categories, bundles, promos, tables, sold_out_ids, disabled_choice_ids, incoming, open_bills, rates, ready, takeaways, reject_reasons, shift_open }: Props) {
    const [cart, setCart] = useState<CartLine[]>([]);
    const [picked, setPicked] = useState<Item | null>(null);
    // Hearts show at once; the server call follows, and a failure puts the heart back.
    const [favourites, setFavourites] = useState(favourite_ids);
    const favour = (item: Item, on: boolean) => {
        const set = (yes: boolean) => setFavourites((f) => (yes ? [...f.filter((id) => id !== item.id), item.id] : f.filter((id) => id !== item.id)));
        set(on);
        fetch(`/favourites/${item.id}`, { method: on ? 'PUT' : 'DELETE', headers: headers() }).then((r) => { if (!r.ok) throw new Error(); }).catch(() => { set(!on); toast.error('Could not save the favourite'); });
    };
    const [panel, setPanel] = useState<Panel>(null);
    const [payingId, setPayingId] = useState<number | null>(null);
    const [justPaid, setJustPaid] = useState<JustPaid | null>(null);
    // Every payment entry goes through startPayment(billId): a dine-in bill with food not served yet asks first.
    const [starting, setStarting] = useState<number | null>(null);
    const startPayment = setStarting;
    // Bill mode: an open bill loaded into the Order Summary, kept fresh from open_bills on every live reload.
    // Its new items are a cart of their own: the new order's cart and form wait, hidden, until bill mode ends.
    const [billId, setBillId] = useState<number | null>(null);
    const [billCart, setBillCart] = useState<CartLine[]>([]);
    const bill = open_bills.find((b) => b.id === billId) ?? null;
    // Cart lines follow the current promo, not the one live when they were added (bundles never get one).
    const fresh = (ls: CartLine[]) => ls.map((l) => (l.item.bundle ? l : { ...l, item: { ...l.item, promos: promos[l.item.id] ?? [] } }));
    const lines = bill ? billCart : cart;
    const inCart: Record<number, number> = {};
    for (const l of lines) inCart[l.item.id] = (inCart[l.item.id] ?? 0) + l.qty;
    const setLines = bill ? setBillCart : setCart;
    const loadBill = (b: OpenBill | null) => { setBillCart([]); setBillId(b?.id ?? null); };
    const startingBill = open_bills.find((b) => b.id === starting);
    const paying = open_bills.find((b) => b.id === payingId);
    // A split keeps its last copy of the bill: the bill leaves open_bills the moment the last guest pays, and the dialog still shows the summary.
    const [splitting, setSplitting] = useState<OpenBill | null>(null);
    const splitBill = splitting && (open_bills.find((b) => b.id === splitting.id) ?? splitting);
    const photos = Object.fromEntries(categories.flatMap((c) => c.items.map((i) => [i.id, { src: i.photo_url, category: c.name }])));
    const page = usePage();
    const url = page.url;
    // A cashier who enters POS with no shift is asked to start one; closing the dialog leaves the NoShift banner.
    const canShift = page.props.auth.user.permissions.includes('pos.shift');
    const [prompt, setPrompt] = useState(!shift_open && canShift);
    useEffect(() => { if (shift_open) setPrompt(false); }, [shift_open]);
    // A bill with nothing left to pay must not leave a pending payment that pops up later.
    useEffect(() => { paying && !paying.orders.some((o) => o.lines.some((l) => !l.paid)) && setPayingId(null); }, [paying]);
    const proceed = (b: OpenBill) => { setStarting(null); b.split ? setSplitting(b) : setPayingId(b.id); };
    // The bill reaches open_bills after the order that created it: wait for it, then ask or go on.
    useEffect(() => { startingBill && !unserved(startingBill).n && proceed(startingBill); }, [startingBill]); // eslint-disable-line react-hooks/exhaustive-deps
    useEffect(() => {
        if (billId === null || bill) return;
        loadBill(null);
        // Paid here: a takeaway's response flashes its pickup, a split keeps its dialog; anything else was another device.
        if (!page.flash?.paid_takeaway && !page.flash?.toast && splitting?.id !== billId) toast('This bill was closed on another device.'); // a toast of our own (e.g. the last line removed) explains it already
    }, [billId, bill]); // eslint-disable-line react-hooks/exhaustive-deps
    const receives = (event: string) => !!page.props.notifications?.receives.includes(event);
    // A popup's "View" link (/pos?panel=incoming) opens that panel, from this page or another.
    useEffect(() => {
        const p = new URLSearchParams(url.split('?')[1]).get('panel');
        if (p === 'incoming' || p === 'bills' || p === 'ready') setPanel(p);
    }, [url]);
    // The same, when the popup is used on this page: no visit, so nothing on the screen is lost.
    useEffect(() => {
        const open = (e: Event) => {
            const p = (e as CustomEvent<string>).detail;
            if (p === 'incoming' || p === 'bills' || p === 'ready') setPanel(p);
        };
        window.addEventListener('panel:open', open);

        return () => window.removeEventListener('panel:open', open);
    }, []);
    usePoll(5000, { only: LIVE }); // safety net for a dropped websocket; Echo events reload the same props at once

    // A toast and a chime when an order turns Ready; the first render only learns which orders already are.
    const known = useRef(new Set(ready.map((o) => o.id)));
    const [readyToast, setReadyToast] = useState<string | null>(null);
    const toastTimer = useRef<ReturnType<typeof setTimeout>>(undefined);
    useEffect(() => () => clearTimeout(toastTimer.current), []);
    useEffect(() => {
        // Only users whose role is ticked for "Order ready" hear and see it (the matrix); one popup per order even if the server's copy arrives too.
        const fresh = ready.filter((o) => !known.current.has(o.id));
        known.current = new Set(ready.map((o) => o.id));
        const o = fresh.filter((f) => receives('order_ready') && claim('order_ready', `order:${f.id}`)).pop();
        if (!o) return;
        chime();
        setReadyToast(`Ready · ${o.number} · ${o.type === 'dine_in' ? o.table : `Takeaway ${o.pickup_number ?? ''}`}`);
        // Not cleared on reload: a poll within 8 s must not leave the toast open for good.
        clearTimeout(toastTimer.current);
        toastTimer.current = setTimeout(() => setReadyToast(null), 8000);
    }, [ready]);

    // Live availability is merged in here so the grid and option sheet share one shape with the guest menu.
    const menu = [...bundleCategory(bundles), ...categories.map((c) => ({
        ...c,
        items: c.items.map((i) => ({
            ...i,
            category: c.name,
            rating: ratings[i.id] ?? null,
            promos: promos[i.id] ?? [],
            sold_out: sold_out_ids.includes(i.id),
            option_groups: i.option_groups.map((g) => ({ ...g, choices: g.choices.map((ch) => ({ ...ch, disabled: disabled_choice_ids.includes(ch.id) })) })),
        })),
    }))];

    // A dashboard banner button opens the POS on a category (?category=, 0 is Bundles) and may add one bundle (?bundle=).
    const link = new URLSearchParams(url.split('?')[1]);
    const startCategory = link.get('category') === null ? null : Number(link.get('category'));

    const add = (item: Item) => {
        if (item.bundle ? !isPlain(item.bundle) : item.option_groups.length > 0) return setPicked(item);
        const i = lines.findIndex((l) => l.item.id === item.id && l.choiceIds.length === 0 && !l.note && !l.takeaway);
        setLines(i < 0 ? [...lines, { item, choiceIds: [], note: '', qty: 1 }] : lines.map((l, j) => (j === i ? { ...l, qty: l.qty + 1 } : l)));
    };

    useEffect(() => {
        const wanted = menu.find((c) => c.id === 0)?.items.find((i) => i.id === -Number(link.get('bundle')));
        wanted && !wanted.sold_out && add(wanted);
    }, []); // eslint-disable-line react-hooks/exhaustive-deps

    // Each count is a chip inside its button. Below 1024 the buttons drop the icon to fit beside the summary; on a phone they tighten to keep one row.
    const tool = 'gap-2 border-foreground/25 shadow-e1 active:translate-y-px max-xl:h-10 max-lg:px-3 max-md:gap-1.5 max-md:px-2 max-lg:[&_svg]:hidden';
    const chip = 'min-w-[22px] px-1.5';
    const toolbar = (
        <div data-pos-toolbar className="flex flex-wrap items-center gap-3 max-md:gap-2">
            <Button variant="outline" onClick={() => setPanel('bills')} className={tool}>
                <ReceiptIcon /> Open bills
                {open_bills.length > 0 && <Badge appearance="solid" tone="info" size="sm" className={chip} aria-label={`${open_bills.length} open bills`}>{open_bills.length}</Badge>}
            </Button>
            <Button variant="outline" onClick={() => setPanel('ready')} className={tool}>
                <CheckCircleIcon /> Ready
                <Badge appearance="solid" tone="success" size="sm" className={chip} aria-label={`${ready.length} ready`}>{ready.length}</Badge>
            </Button>
            <Button variant="outline" onClick={() => setPanel('incoming')} className={tool}>
                <QrIcon /> Incoming
                <Badge appearance="solid" tone="danger" size="sm" className={cn(chip, incoming.length > 0 && 'motion-safe:animate-pulse')} aria-label={`${incoming.length} incoming`}>{incoming.length}</Badge>
            </Button>
        </div>
    );

    // Below 1024 the Order Summary lives in a sheet opened from the order bar. It stays mounted in a holder element that moves into the sheet,
    // so closing the sheet keeps the table, guest and takeaway choices as well as the cart.
    const wide = useWide();
    const collapsed = useSidebar().state === 'collapsed';
    const phone = !useMedia('(min-width: 744px)');
    const [orderOpen, setOrderOpen] = useState(false);
    const [total, setTotal] = useState(0);
    const [holder] = useState(() => Object.assign(document.createElement('div'), { className: 'pos-touch flex min-h-0 flex-1 flex-col' }));
    const attach = useCallback((el: HTMLElement | null) => { el && holder.parentElement !== el && el.appendChild(holder); }, [holder]);
    const count = lines.reduce((n, l) => n + l.qty, 0) + (bill?.orders.flatMap((o) => o.lines).filter((l) => !l.paid && !l.payment_id).reduce((n, l) => n + l.qty, 0) ?? 0);
    useEffect(() => { count === 0 && !bill && setOrderOpen(false); }, [count, bill]);
    // Wide: the holder is invisible (`contents`) inside the inline slot; narrow: it fills the sheet. One summary mounted either way, so rotating keeps its fields.
    useLayoutEffect(() => { holder.className = wide ? 'contents' : 'pos-touch flex min-h-0 flex-1 flex-col'; }, [wide, holder]);
    useEffect(() => { wide && setOrderOpen(false); }, [wide]); // rotating back must not reopen the sheet
    const barShown = !wide && (count > 0 || !!bill);

    const sent = () => setOrderOpen(false);
    const summaries = (
        <>
            <div className={bill ? 'hidden' : 'contents'}>
                <OrderSummary cart={fresh(cart)} onChange={setCart} tables={tables} rates={rates} shiftOpen={shift_open} onPay={startPayment} inSheet={!wide} onQuote={bill ? undefined : setTotal} onSent={sent} />
            </div>
            {bill && <OrderSummary key={bill.id} cart={fresh(billCart)} onChange={setBillCart} tables={tables} rates={rates} shiftOpen={shift_open} onPay={startPayment} bill={bill} onExit={() => loadBill(null)} inSheet={!wide} onQuote={setTotal} onSent={sent} />}
        </>
    );

    const PickSheet = picked?.bundle ? BundleSheet : ItemSheet;

    return (
        <>
            <Head title="POS" />
            {echoIsConfigured() && <Live receives={receives('qr_order_waiting')} />}
            <div className={cn('pos-touch flex flex-1 flex-col gap-6 px-4 pb-4 md:-mt-1 md:px-0 md:pb-px lg:flex-row lg:items-start', barShown && 'pb-[calc(5.5rem+env(safe-area-inset-bottom))] md:pb-[calc(5.5rem+env(safe-area-inset-bottom))]')}>
                {!wide && !shift_open && <NoShift />}
                <MenuGrid categories={menu} favourites={favourites} onFavourite={favour} onAdd={add} toolbar={toolbar} initialCategory={startCategory} inCart={inCart} />
                {wide && <div ref={attach} className="contents" />}
                {createPortal(summaries, holder)}
            </div>
            {barShown && <OrderBar count={count} total={total} label={bill ? bill.table ?? `Takeaway ${bill.guest_name}` : undefined} onOpen={() => setOrderOpen(true)} />}
            {!wide && (
                <Sheet open={orderOpen} onOpenChange={setOrderOpen}>
                    <SheetContent side={phone ? 'bottom' : 'right'} close={false} aria-describedby={undefined}
                        className={phone ? 'max-h-[90dvh] rounded-t-2xl' : 'w-[min(420px,calc(100vw-24px))] sm:max-w-none'}>
                        <div className="flex items-center justify-between px-5 pt-3">
                            <SheetTitle className="sr-only">Order summary</SheetTitle>
                            <SheetClose asChild><Button variant="ghost" size="icon" className="ml-auto size-10" aria-label="Close order"><XIcon /></Button></SheetClose>
                        </div>
                        <div ref={attach} className="flex min-h-0 flex-1 flex-col" />
                    </SheetContent>
                </Sheet>
            )}

            {picked && <PickSheet key={picked.id} item={picked} onClose={() => setPicked(null)} onAdd={(l) => { setLines(addLine(lines, l)); setPicked(null); }} />}
            <IncomingOrders orders={incoming} reasons={reject_reasons} shiftOpen={shift_open} open={panel === 'incoming'} onOpenChange={(o) => setPanel(o ? 'incoming' : null)} />
            <OpenBills bills={open_bills} takeaways={takeaways} open={panel === 'bills'} onOpenChange={(o) => setPanel(o ? 'bills' : null)} onLoad={(b) => { setPanel(null); loadBill(b); !wide && setOrderOpen(true); }} />
            {startingBill && unserved(startingBill).n > 0 && <ConfirmUnserved bill={startingBill} onCancel={() => setStarting(null)} onConfirm={() => proceed(startingBill)} />}
            {paying && paying.orders.some((o) => o.lines.some((l) => !l.paid)) /* never a Rp 0 payment */ && <PaymentDialog key={paying.id} bill={paying} rates={rates} onClose={() => setPayingId(null)} onPaidTakeaway={setJustPaid} onSplit={() => { setSplitting(paying); setPayingId(null); }}
                onPayLater={paying.type === 'takeaway' && !paying.orders.some((o) => o.lines.some(isPaid)) ? () => { setPayingId(null); if (billId === paying.id) loadBill(null); toast.success(`Saved in Open bills under ${paying.guest_name}`); } : undefined} />}
            {splitBill && <SplitDialog key={splitBill.id} bill={splitBill} rates={rates} photos={photos} onClose={() => setSplitting(null)} />}
            {prompt && <ClockInDialog onClose={() => setPrompt(false)} />}
            {justPaid && <PickupDialog paid={justPaid} onClose={() => setJustPaid(null)} />}
            {readyToast && (
                <div className={cn('fixed bottom-6 z-40 max-md:left-4', collapsed ? 'left-[calc(var(--sidebar-width-icon)+42px)]' : 'left-[calc(var(--sidebar-width)+42px)]', barShown && 'bottom-24')}><Toast tone="success">{readyToast}</Toast></div>
            )}
            <ReadyToServe orders={ready} open={panel === 'ready'} onOpenChange={(o) => setPanel(o ? 'ready' : null)} />
        </>
    );
}

type OrderEvent = Pick<OrderCard, 'id' | 'number' | 'status' | 'source' | 'type' | 'table' | 'pickup_number'> & { lines: { qty: number }[] };

/** Private 'cashier' channel: refresh the live props at once, and show the QR-order popup right away (the server's copy for the same order is then skipped). */
function Live({ receives }: { receives: boolean }) {
    useEcho<OrderEvent>('cashier', 'OrderUpdated', (e) => {
        router.reload({ only: LIVE });
        if (receives && e.status === 'waiting' && e.source === 'qr') {
            const n = e.lines.reduce((n, l) => n + l.qty, 0);
            announceLocal({
                event: 'qr_order_waiting', subject: `order:${e.id}`, title: `New QR order · ${e.table ?? 'Takeaway'}`, detail: `${n} items · just now`, tone: 'warning', icon: 'qr', sound: true, popup: true,
                popup_actions: [{ label: 'View', url: '/pos?panel=incoming', method: 'get', data: {}, variant: 'ghost' }, { label: 'Accept', url: `/orders/${e.id}/accept`, method: 'post', data: {}, variant: 'primary' }],
            });
        }
    });

    return null;
}
