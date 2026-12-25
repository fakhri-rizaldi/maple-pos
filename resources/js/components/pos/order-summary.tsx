import { router, usePage } from '@inertiajs/react';
import { ArrowRightIcon, BagIcon, EditIcon, MinusIcon, PauseIcon, TrashIcon, UtensilsIcon, XIcon } from '@/components/icons';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { flipUnits, promoOff, unit } from '@/components/item-sheet';
import type { CartLine } from '@/components/item-sheet';
import { PartList } from '@/components/maple/bundle-lines';
import { MenuPhoto } from '@/components/maple/menu-photo';
import { Money } from '@/components/maple/money';
import { NoShift } from '@/components/pos/no-shift';
import { STATUS } from '@/components/pos/open-bills';
import { IN_KITCHEN, VoidDialog } from '@/components/pos/void-dialog';
import { QuantityStepper } from '@/components/maple/quantity-stepper';
import { TakeawayCount } from '@/components/takeaway-count';
import type { TakeawayAsk } from '@/components/takeaway-count';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { lineRows, noPicks, orderErrors, orderPayload, partLines } from '@/lib/bundles';
import { printKitchenTickets } from '@/lib/printer';
import { cn, uuid } from '@/lib/utils';
import { formatRupiah, quote } from '@/lib/money';
import { timeOf } from '@/types/pos';
import type { OpenBill, OrderCard, PosTable, Rates } from '@/types/pos';

const PHONE = /^(\+62|08)\d{7,13}$/;
const TONE: Record<OrderCard['status'], 'neutral' | 'warning' | 'success' | 'info'> = { waiting: 'neutral', pending: 'neutral', cooking: 'warning', ready: 'success', served: 'info', picked_up: 'info' };

/**
 * Cart, order type and guest details. Prices shown here are a preview: the server prices every line again.
 * Bill mode (`bill` set, the parent remounts per bill): table and guest are the bill's, its orders show read-only, the cart is new items for it.
 */
export function OrderSummary({ cart, onChange, tables, rates, shiftOpen, onPay, bill = null, onExit, inSheet = false, onQuote, onSent }: { cart: CartLine[]; onChange: (cart: CartLine[]) => void; tables: PosTable[]; rates: Rates; shiftOpen: boolean; onPay: (billId: number) => void; bill?: OpenBill | null; onExit?: () => void; inSheet?: boolean; onQuote?: (total: number) => void; onSent?: () => void }) {
    const [type, setType] = useState<'dine_in' | 'takeaway'>(bill?.type ?? 'dine_in');
    const [tableId, setTableId] = useState(bill?.table_id ? String(bill.table_id) : '');
    const [name, setName] = useState('');
    const [phone, setPhone] = useState('');
    const [noteOpen, setNoteOpen] = useState<number | null>(null);
    const [ask, setAsk] = useState<TakeawayAsk | null>(null);
    const [sending, setSending] = useState(false);
    const [errors, setErrors] = useState<string[]>([]);
    const key = useRef<string | null>(null); // a retry of the same order reuses its key; any change gets a new one

    useEffect(() => {
        key.current = null;
    }, [cart, type, tableId, name, phone]);

    // A table with an open bill keeps that bill's guest: the order joins the bill, so there is no new name to type.
    const table = type === 'dine_in' ? tables.find((t) => String(t.id) === tableId) : undefined;
    const seated = table?.guest ?? null;
    const knownPhone = table?.phone ?? null; // already on the bill: shown, not sent again
    const guest = bill?.guest_name ?? seated ?? name.trim();
    const isPaid = (l: { paid?: boolean; payment_id: number | null }) => l.paid || l.payment_id !== null;
    // Only unpaid lines still count: the same set the Payment dialog pays (the bill's orders are all payable ones).
    const ordered = bill?.orders.flatMap((o) => o.lines).filter((l) => !isPaid(l)) ?? [];
    const q = quote([...ordered.map((l) => ({ amount: l.qty * l.unit_price, discount: l.discount_amount, takeaway: l.takeaway ?? false })), ...cart.map((l) => ({ amount: unit(l) * l.qty, discount: promoOff(l), takeaway: type === 'dine_in' && (l.takeaway ?? false) }))], null, type === 'takeaway' && !rates.service_takeaway_orders ? { ...rates, service: 0 } : rates);
    useEffect(() => onQuote?.(q.total), [q.total, onQuote]);
    const phoneBad = seated === null && phone !== '' && !PHONE.test(phone);
    const canSend = shiftOpen && !sending && cart.length > 0 && guest !== '' && !phoneBad && (type === 'takeaway' || tableId !== '');
    const setLine = (i: number, patch: Partial<CartLine> | null) => onChange(patch === null ? cart.filter((_, j) => j !== i) : cart.map((l, j) => (j === i ? { ...l, ...patch } : l)));
    const clear = () => {
        onChange([]);
        setName('');
        setPhone('');
        if (!bill) setTableId(''); // bill mode keeps sending to the bill's table
        setErrors([]);
    };

    /** thenPay: save/send the order, then open the payment for its bill (the server flashes the bill id). */
    const send = (thenPay = false) => {
        key.current ??= uuid();
        setSending(true);
        setErrors([]);
        router.post(
            '/orders',
            {
                idempotency_key: key.current,
                type,
                table_id: type === 'dine_in' ? Number(tableId) : null,
                bill_id: bill && type === 'takeaway' ? bill.id : null, // more items for a held takeaway
                guest_name: guest,
                guest_phone: seated === null && phone ? phone : null,
                hold: !thenPay && type === 'takeaway', // a held takeaway is an open bill; Pay now closes it at once
                ...orderPayload(cart),
            },
            { preserveScroll: true, onSuccess: (page) => { clear(); onSent?.(); void printKitchenTickets((page.flash.kitchen_orders as number[] | undefined) ?? []); if (thenPay) onPay(Number(page.flash.bill_id)); }, onError: (e) => setErrors(orderErrors(e, cart)), onFinish: () => setSending(false) },
        );
    };

    const takeaway = type === 'takeaway';
    // Ordered rows the kitchen has not served and nobody paid for can still change (a held takeaway: remove only), unless an equal split fixed the shares; the server checks it again.
    const rows = !bill ? [] : bill.orders.flatMap((o) => lineRows(o.lines, (l) => l.qty * l.unit_price - l.discount_amount).filter((r) => !r.child).map((r) => ({ o, r, locked: bill.split?.mode === 'equal' ? 'Split equally' : r.lines.every(isPaid) ? 'Paid' : ['served', 'picked_up'].includes(o.status) ? 'Served' : r.lines.some(isPaid) ? 'Paid' : null })));
    const open = rows.filter((x) => !x.locked);
    const on = (x: (typeof rows)[number]) => x.r.lines.every((l) => l.takeaway);
    const allOn = (cart.length > 0 || open.length > 0) && cart.every((l) => l.takeaway) && open.every(on);
    /** Marks ordered rows one order at a time (a second visit would cancel the first); a refused one is told, and the rest still go. */
    const markOrdered = (xs: typeof rows, value: boolean, failed: string[] = [], total = xs.length, units: number | null = null) => {
        const [x, ...rest] = xs;
        if (!x) return failed.length > 0 && total > 1 ? void toast.error(`Some items couldn't change: ${failed.join(', ')}`) : undefined;
        router.post(`/orders/${x.o.id}/takeaway`, { line_ids: x.r.lines.map((l) => l.id), takeaway: value, units }, {
            preserveScroll: true,
            onError: (e) => { failed.push(x.r.name); if (total === 1) toast.error(Object.values(e)[0] ?? "This item can't change any more."); },
            onFinish: () => markOrdered(rest, value, failed, total),
        });
    };
    /** One ordered row's switch: a plain line of 2+ asks how many units move (the server splits the line). */
    const flipOrdered = (x: (typeof rows)[number], value: boolean) =>
        !x.r.bundle && x.r.qty > 1 ? setAsk({ name: x.r.name, qty: x.r.qty, takeaway: value, apply: (n) => markOrdered([x], value, [], 1, n < x.r.qty ? n : null) }) : markOrdered([x], value);
    /** A cart line's switch: 2+ units ask how many move. */
    const flipCart = (i: number, value: boolean) =>
        cart[i].qty > 1 ? setAsk({ name: cart[i].item.name, qty: cart[i].qty, takeaway: value, apply: (n) => onChange(flipUnits(cart, i, n, value)) }) : onChange(flipUnits(cart, i, 1, value));
    const [removing, setRemoving] = useState<string | null>(null);
    const [wasting, setWasting] = useState<{ o: OrderCard; ids: number[] } | null>(null);
    const canRemove = usePage().props.auth.user.permissions.includes('pos.void_before_kitchen');
    /** Pending lines only: the server re-checks under the order lock and the row goes only when it agrees (no optimistic removal). A bundle goes whole. */
    const removeOrdered = (x: (typeof rows)[number], one: boolean) => {
        setRemoving(`${x.o.id}-${x.r.key}`);
        router.post(`/orders/${x.o.id}/void`, { line_ids: [x.r.lines[0].id], reason: 'Guest changed mind', before_kitchen: true, units: one ? 1 : null }, {
            preserveScroll: true,
            onError: (e) => void toast.error(Object.values(e)[0] ?? "Couldn't change this item."),
            onFinish: () => setRemoving(null),
        });
    };
    const markAll = () => {
        const value = !allOn;
        onChange(cart.map((l) => ({ ...l, takeaway: value })));
        markOrdered(open.filter((x) => on(x) !== value), value);
    };
    const phoneField = (
        <Input size="sm" label="Phone (optional)" type="tel" inputMode="tel" placeholder="0812..." value={seated !== null ? (knownPhone ?? '') : phone} disabled={seated !== null} error={phoneBad ? 'Use 08… or +62…' : undefined}
            onChange={(e) => setPhone(e.target.value.replace(/\s/g, ''))} />
    );
    const row = (label: string, amount: string, strong?: boolean) => (
        <div className="flex items-center justify-between">
            <span className={strong ? 'text-body-strong' : 'text-body text-subtle-foreground'}>{label}</span>
            <span className={strong ? 'text-price tabular-nums' : 'text-body tabular-nums'}>{amount}</span>
        </div>
    );

    return (
        <aside className={cn('flex w-full flex-col gap-3.5 bg-card p-5', inSheet ? 'min-h-0 flex-1 overflow-y-auto' : 'shrink-0 rounded-[20px] shadow-e1 lg:sticky lg:top-[19px] lg:h-[calc(100dvh-35px-var(--shell-header,0px))] lg:w-[340px] xl:w-[380px] max-xl:overflow-y-auto')} aria-label="Order summary">
            {bill ? (
                <div className="flex items-center justify-between gap-2">
                    <h2 className="text-h4">{bill.table ?? 'Takeaway'} · {bill.guest_name} · Open bill</h2>
                    <Button variant="ghost" size="icon" aria-label="Close bill" onClick={onExit}><XIcon /></Button>
                </div>
            ) : (
                <>
                    <div className="flex items-center justify-between">
                        <div>
                            <h2 className="text-h4">Order Summary</h2>
                            <p className="text-caption text-muted-foreground">{takeaway ? 'Takeaway · pickup number after payment' : 'Dine in at the cashier'}</p>
                        </div>
                        <Button variant="ghost" size="sm" onClick={clear} disabled={cart.length === 0 && !name}>
                            <TrashIcon /> Clear
                        </Button>
                    </div>

                    <div className="flex items-center gap-3 rounded-md bg-primary-soft px-3 py-2.5">
                        <span className="grid size-9 shrink-0 place-items-center rounded-full bg-card text-primary">{takeaway ? <BagIcon size={20} /> : <UtensilsIcon size={20} />}</span>
                        <div className="min-w-0 flex-1">
                            <p className="text-body-strong">{takeaway ? 'Takeaway' : 'Dine in'} · at the cashier</p>
                            <p className="text-caption text-subtle-foreground">{takeaway ? 'Dine-in guests order from the table QR' : 'Takeaway guests pay up front'}</p>
                        </div>
                        <Button variant="link" size="sm" onClick={() => setType(takeaway ? 'dine_in' : 'takeaway')}>{takeaway ? 'Dine in' : 'Takeaway'}</Button>
                    </div>

                    <div className="grid grid-cols-2 gap-2.5">
                        {takeaway ? (
                            <>
                                <Input size="sm" label="Name for pickup" value={name} maxLength={100} onChange={(e) => setName(e.target.value)} />
                                {phoneField}
                            </>
                        ) : (
                            <>
                                <div className="flex flex-col gap-1.5">
                                    <span className="text-body-strong">Table</span>
                                    <Select value={tableId} onValueChange={setTableId}>
                                        <SelectTrigger aria-label="Table"><SelectValue placeholder="Pick a table" /></SelectTrigger>
                                        <SelectContent>
                                            {tables.map((t) => <SelectItem key={t.id} value={String(t.id)}>{t.guest !== null ? <>{t.name} <span className="text-warning">●</span> {t.guest}</> : `${t.name} · ${t.area}`}</SelectItem>)}
                                        </SelectContent>
                                    </Select>
                                </div>
                                <Input size="sm" label="Guest name" value={seated ?? name} disabled={seated !== null} maxLength={100} onChange={(e) => setName(e.target.value)} />
                                <div className="col-span-2">{phoneField}</div>
                                {seated !== null && <p role="status" className="col-span-2 text-caption text-muted-foreground">{table?.paid ? `Paid bill · this order starts a new bill for ${seated}` : <>Open bill · this order is added to {seated}&apos;s bill</>}</p>}
                            </>
                        )}
                    </div>
                </>
            )}

            <hr className="border-border" />
            {!takeaway && (cart.length > 0 || open.length > 0) && <Button variant="outline" size="sm" className="self-start" onClick={markAll}>{allOn ? 'Dine in all' : 'Takeaway all'}</Button>}
            <div className="-mx-1 flex min-h-24 flex-1 flex-col gap-3.5 overflow-y-auto px-1">
                {bill && (
                    <section aria-label="Already ordered" className="flex flex-col gap-2">
                        <h3 className="text-body-strong">Already ordered</h3>
                        {bill.orders.map((o, k) => (
                            // Who placed each order: anyone with the table's QR can order on this bill.
                            <div key={o.id} className="flex flex-col gap-2">
                                <p className="text-caption text-muted-foreground">Order {k + 1} · {o.ordered_by} · {timeOf(o.created_at)} · {o.source === 'qr' ? 'QR' : 'Cashier'}</p>
                                {lineRows(o.lines, (l) => l.qty * l.unit_price - l.discount_amount).map(({ line: l, ...r }) => {
                                    const x = rows.find((y) => y.o === o && y.r.key === r.key);
                                    return (
                                        <div key={`${o.id}-${r.key}`} className={`flex flex-col gap-1 ${r.child ? 'pl-5 text-muted-foreground' : ''} ${r.lines.every(isPaid) ? 'opacity-60' : ''}`}>
                                            <div className="flex items-center gap-2 text-body-sm">
                                                <span className="min-w-0 flex-1">{r.qty} × {r.name}{!!l?.options.length && <span className="text-muted-foreground"> · {l.options.join(', ')}</span>}</span>
                                                {!r.child && (r.lines.every(isPaid) ? <Badge tone="success">Paid</Badge> : <Badge tone={TONE[o.status]}>{STATUS[o.status]}</Badge>)}
                                                {r.amount !== null && <Money amount={r.amount} className="w-[76px] shrink-0 text-right" />}
                                            </div>
                                            {l?.note && <p className="text-caption text-muted-foreground [overflow-wrap:anywhere]">Note: {l.note}</p>}
                                            {x && !(takeaway && x.locked) && (
                                                <div className="flex items-center gap-1.5">
                                                    {takeaway ? <span className="mr-auto" /> : <span title={x.locked ?? undefined} className="mr-auto"><Switch size="sm" label="Takeaway" aria-label={`Takeaway ${r.name}`} checked={on(x)} disabled={!!x.locked} onCheckedChange={(v) => flipOrdered(x, v)} /></span>}
                                                    {/* Served rows are locked for the takeaway switch only: a mistake found at the table is still written off. */}
                                                    {IN_KITCHEN.includes(o.status) && (!x.locked || x.locked === 'Served') && !x.r.lines.some(isPaid) && (
                                                        <Button variant="outline" size="sm" className="max-xl:min-h-10" aria-label={`Waste: restaurant mistake, ${r.name}`} onClick={() => setWasting({ o, ids: x.r.lines.map((l) => l.id) })}>Waste: restaurant mistake</Button>
                                                    )}
                                                    {canRemove && (o.status === 'pending' || (takeaway && o.status === 'waiting')) && !x.locked && (
                                                        <>
                                                            {!r.bundle && <Button variant="outline" size="sm" className="w-[26px] px-0 max-xl:w-10" aria-label={`Remove one ${r.name}`} disabled={removing !== null} onClick={() => removeOrdered(x, true)}><MinusIcon /></Button>}
                                                            <Button variant="outline" size="sm" className="w-[26px] px-0 max-xl:w-10" aria-label={`Remove ${r.name}`} disabled={removing !== null} onClick={() => removeOrdered(x, false)}><TrashIcon /></Button>
                                                        </>
                                                    )}
                                                </div>
                                            )}
                                        </div>
                                    );
                                })}
                            </div>
                        ))}
                    </section>
                )}
                {bill && cart.length > 0 && <h3 className="text-body-strong">New items</h3>}
                {!bill && cart.length === 0 && <p className="py-6 text-center text-body-sm text-muted-foreground">Add menu items to start an order.</p>}
                {cart.map((l, i) => {
                    const off = promoOff(l);
                    return (
                    <div key={i} className="flex flex-col gap-1.5">
                        <div className="flex items-center gap-3 max-xl:flex-wrap">
                            <MenuPhoto src={l.item.photo_url} category={l.item.category} className="size-11 rounded-md" />
                            <div className="min-w-0 flex-1 max-xl:min-w-32">
                                <p className="text-body-strong">{l.item.name}</p>
                                <Money amount={unit(l)} className="block text-caption text-muted-foreground" />
                                {l.choiceIds.length > 0 && (
                                    <p className="text-caption text-muted-foreground">{l.item.option_groups.flatMap((g) => g.choices).filter((c) => l.choiceIds.includes(c.id)).map((c) => c.name).join(', ')}</p>
                                )}
                            </div>
                            <QuantityStepper value={l.qty} min={0} max={99} itemLabel={l.item.name} className="max-xl:ml-14 max-xl:h-11 max-xl:[&_button]:size-10" onChange={(n) => setLine(i, n === 0 ? null : { qty: n })} />
                            <span className="flex w-[76px] shrink-0 flex-col items-end max-xl:ml-auto">
                                <Money amount={unit(l) * l.qty - off} className="text-right text-[13px] font-semibold" />
                                {off > 0 && <s className="text-caption text-muted-foreground"><Money amount={unit(l) * l.qty} /></s>}
                            </span>
                        </div>
                        {l.item.bundle && <PartList lines={partLines(l.item, l.picks ?? noPicks, l.qty)} className="ml-14" />}
                        {!takeaway && <span className="ml-14 self-start"><Switch size="sm" label="Takeaway" aria-label={`Takeaway ${l.item.name}`} checked={l.takeaway ?? false} onCheckedChange={(v) => flipCart(i, v)} /></span>}
                        {l.item.allow_notes && (noteOpen === i ? (
                            <Input size="sm" className="ml-14 w-auto" aria-label={`Note for ${l.item.name}`} placeholder="Note for the kitchen" maxLength={200} value={l.note} autoFocus
                                onBlur={() => setNoteOpen(null)} onKeyDown={(e) => e.key === 'Enter' && setNoteOpen(null)} onChange={(e) => setLine(i, { note: e.target.value })} />
                        ) : (
                            <button className={`ml-14 flex items-center gap-1.5 self-start text-caption ${l.note ? 'text-subtle-foreground' : 'text-link'}`} aria-label={l.note ? `Edit note for ${l.item.name}` : undefined} onClick={() => setNoteOpen(i)}>
                                <EditIcon size={12} /> {l.note || 'Add note'}
                            </button>
                        ))}
                    </div>
                );
                })}
            </div>

            {errors.length > 0 && (
                <div role="alert" className="rounded-lg bg-destructive/10 p-3 text-body-sm text-destructive">
                    {errors.map((e) => <p key={e}>{e}</p>)}
                </div>
            )}

            <hr className="border-border" />
            {row('Subtotal', formatRupiah(q.subtotal))}
            {q.service > 0 && row(`Service ${rates.service}%`, formatRupiah(q.service))}
            {row(`Tax ${rates.tax}%`, formatRupiah(q.tax))}
            {q.rounding !== 0 && row('Rounding', `${q.rounding > 0 ? '+' : '−'}${formatRupiah(Math.abs(q.rounding))}`)}
            {row('Total', formatRupiah(q.total), true)}
            {!shiftOpen && !inSheet && <NoShift />}
            {!shiftOpen && inSheet && <p role="status" className="text-center text-caption text-muted-foreground">Start a shift to send or pay</p>}
            {wasting && <VoidDialog key={wasting.ids[0]} order={wasting.o} lineIds={wasting.ids} onClose={() => setWasting(null)} />}
            <TakeawayCount ask={ask} onClose={() => setAsk(null)} />
            {/* Short tablet screens: the whole summary scrolls and Send/Pay stay pinned at its bottom. */}
            <div className="flex gap-2.5 max-xl:sticky max-xl:-bottom-5 max-xl:-mx-5 max-xl:-my-2 max-xl:-mb-5 max-xl:bg-card max-xl:px-5 max-xl:py-2 max-xl:pb-5">
                {bill && cart.length === 0 ? (
                    <div className="flex flex-1 flex-col gap-1.5">
                        <Button size="lg" className="w-full" disabled={!shiftOpen || ordered.length === 0} onClick={() => onPay(bill.id)}>{takeaway ? `Pay now · ${formatRupiah(q.total)}` : 'Pay bill'} <ArrowRightIcon /></Button>
                        {ordered.length === 0 && <p role="status" className="text-center text-caption text-muted-foreground">Nothing to pay yet{bill.waiting_qr > 0 && ' · Accept the new QR order first (Incoming)'}</p>}
                    </div>
                ) : takeaway ? (
                    <>
                        {/* Icon only beside the narrow tablet summary, so Pay now and its total fit. */}
                        <Button variant="secondary" size="lg" className="max-lg:px-3" disabled={!canSend} onClick={() => send()}><PauseIcon /> <span className="max-lg:sr-only">Hold</span></Button>
                        <Button size="lg" className="flex-1" disabled={!canSend} loading={sending} onClick={() => send(true)}>Pay now · {formatRupiah(q.total)} <ArrowRightIcon /></Button>
                    </>
                ) : (
                    <Button size="lg" className="flex-1" disabled={!canSend} loading={sending} onClick={() => send()}>Send to kitchen</Button>
                )}
            </div>
        </aside>
    );
}
