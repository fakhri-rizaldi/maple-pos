import { Link, router, usePage } from '@inertiajs/react';
import { useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { ArrowRightIcon, BanknoteIcon, CheckCircleIcon, CheckIcon, ChevronLeftIcon, EditIcon, PrinterIcon } from '@/components/icons';
import { IconButton } from '@/components/maple/icon-button';
import { MenuPhoto } from '@/components/maple/menu-photo';
import { Money } from '@/components/maple/money';
import { QuantityStepper } from '@/components/maple/quantity-stepper';
import { QrisPanel, SoonTile } from '@/components/pos/soon-method';
import { PosDialog } from '@/components/pos/pos-panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { formatRupiah, quote, quoteTaxRows } from '@/lib/money';
import { printAfterPayment, printReceiptInFrame } from '@/lib/printer';
import { cn, uuid } from '@/lib/utils';
import type { OpenBill, OrderCardLine, Rates } from '@/types/pos';

type Part = { payment_id: number; total: number; method?: string; name?: string | null };
/** One unit of a line; `i` counts the units of that line. */
type Unit = { line: OrderCardLine; i: number };
type View = 'split' | 'done' | { pay: number };

/**
 * Split a dine-in bill between guests, cash only. Every unit of a line goes to one guest (a legacy bill already split equally, total ÷ guests, can still be finished). Each guest pays in turn (a normal payment each) and the dialog stays open; the server fixes the mode and number of guests with the first
 * payment, rejects discounts from then on, and never takes more than the balance. `bill` is the live bill, or the last copy of it once it has closed.
 */
export function SplitDialog({ bill, rates, photos, onClose }: { bill: OpenBill; rates: Rates; photos: Record<number, { src: string | null; category: string }>; onClose: () => void }) {
    const mode = bill.split?.mode === 'equal' ? 'equal' : 'item'; // equal only finishes a legacy equal split: new splits are by item
    const [parts, setParts] = useState(bill.split?.parts ?? 2);
    const [assign, setAssign] = useState<Record<number, (number | undefined)[]>>({}); // line id → the guest of each unpaid unit
    const [paid, setPaid] = useState<Record<number, Part>>(Object.fromEntries((bill.split?.paid ?? []).map((p) => [p.guest, p])));
    const [names, setNames] = useState<Record<number, string>>(Object.fromEntries((bill.split?.paid ?? []).map((p) => [p.guest, p.name ?? ''])));
    const [renaming, setRenaming] = useState<{ g: number; before: string } | null>(null);
    const refocus = useRef<number | null>(null); // the guest whose name button gets the focus back after Enter or Escape
    const [view, setView] = useState<View>('split');
    const [closedAt, setClosedAt] = useState<string | null>(null);
    const [paying, setPaying] = useState(false);
    const [errors, setErrors] = useState<string[]>([]);
    const [receivedText, setReceivedText] = useState('');
    const qrisUrl = usePage<{ qris_url?: string | null }>().props.qris_url;
    const [method, setMethod] = useState<'cash' | 'qris'>('cash');
    const key = useRef<string | null>(null);
    const locked = mode === 'equal'; // an equal split fixes the guests; by item, guests can be added (never removed below those already counted) for lines ordered later

    const lines = bill.orders.flatMap((o) => o.lines);
    const guestOfPayment = Object.fromEntries(Object.entries(paid).map(([g, p]) => [p.payment_id, Number(g)]));
    const isPaid = (u: Unit) => u.line.payment_id !== null;
    const guestOf = (u: Unit) => (u.line.payment_id !== null ? guestOfPayment[u.line.payment_id] : assign[u.line.id]?.[u.i]);
    // Units of the same item stay together and paid ones come first: paying part of a line moves those units to a new line at the end of the order.
    const same = (a: OrderCardLine, b: OrderCardLine) => a.name === b.name && a.unit_price === b.unit_price;
    const units: Unit[] = lines.filter((l, i) => lines.findIndex((x) => same(x, l)) === i)
        .flatMap((first) => lines.filter((l) => same(l, first)).sort((a, b) => Number(b.payment_id !== null) - Number(a.payment_id !== null)))
        .flatMap((line) => Array.from({ length: line.qty }, (_, i) => ({ line, i })));
    const unpaid = units.filter((u) => !isPaid(u));
    const nth = (u: Unit) => {
        const all = units.filter((x) => same(x.line, u.line));
        return `${all.indexOf(u) + 1} of ${all.length}`;
    };
    // Per line: n units carry floor(d*n/qty) of its promo, as OrderService::splitLine does.
    const quoteOf = (us: Unit[]) => {
        const units = new Map<OrderCardLine, number>();
        us.forEach((u) => units.set(u.line, (units.get(u.line) ?? 0) + 1));
        const parts = [...units.entries()].map(([l, n]) => ({ amount: l.unit_price * n, discount: Math.floor((l.discount_amount * n) / l.qty), takeaway: l.takeaway ?? false }));
        return { ...quote(parts, null, rates), promo: parts.reduce((n, p) => n + p.discount, 0) };
    };
    const guests = Array.from({ length: parts }, (_, i) => i + 1);
    const label = (g: number) => names[g]?.trim() || `Guest ${g}`;

    const equalTotal = bill.split?.total ?? quoteOf(unpaid).total;
    const share = (g: number) => (g === parts ? equalTotal - Math.floor(equalTotal / parts) * (parts - 1) : Math.floor(equalTotal / parts));
    const owed = (g: number) => (mode === 'equal' ? share(g) : quoteOf(unpaid.filter((u) => guestOf(u) === g)).total);
    const amountOf = (g: number) => paid[g]?.total ?? owed(g);
    const next = guests.find((g) => !paid[g] && (mode === 'equal' || unpaid.some((u) => guestOf(u) === g)));
    const unassigned = unpaid.filter((u) => !guestOf(u)).length;
    const taken = Object.values(paid).reduce((n, p) => n + p.total, 0);
    const billTotal = mode === 'equal' ? equalTotal : unassigned > 0 ? taken + quoteOf(unpaid).total : guests.reduce((n, g) => n + amountOf(g), 0);

    const changeParts = (n: number) => { setParts(n); setAssign(Object.fromEntries(Object.entries(assign).map(([id, gs]) => [id, Array.from(gs, (g) => (g && g <= n ? g : undefined))]))); };
    const assignTo = (u: Unit, g: number) => setAssign({ ...assign, [u.line.id]: Array.from({ length: u.line.qty }, (_, i) => (i === u.i ? g : assign[u.line.id]?.[i])) });
    const received = Number(receivedText || 0);
    const touch = () => (key.current = null);

    const confirm = (g: number, mine: Unit[], due: number) => {
        if (method === 'cash' && received < due) return setErrors(['Cash received is less than the total']);
        key.current ??= uuid();
        setPaying(true);
        setErrors([]);
        const counts: Record<number, number> = {};
        mine.forEach((u) => (counts[u.line.id] = (counts[u.line.id] ?? 0) + 1));
        const body = mode === 'equal'
            ? { idempotency_key: key.current, parts, received, name: names[g]?.trim() || null }
            : { idempotency_key: key.current, line_ids: Object.keys(counts).map(Number), line_discounts: [], bill_discount: null, received, split: { guest: g, parts, units: counts, name: names[g]?.trim() || null }, method, ...(method === 'qris' && { received: due }) };
        router.post(mode === 'equal' ? `/bills/${bill.id}/shares` : `/bills/${bill.id}/payments`, body, {
            preserveScroll: true, preserveState: true,
            onSuccess: (page) => {
                const p = page.flash.split_paid as { payment_id: number; guest: number; name: string | null; total: number; method: string; closed: boolean; closed_at: string | null } | undefined;
                if (!p) return;
                void printAfterPayment(p.payment_id);
                setPaid((x) => ({ ...x, [p.guest]: { payment_id: p.payment_id, total: p.total, method: p.method } }));
                setNames((x) => ({ ...x, [p.guest]: p.name ?? '' }));
                setAssign((x) => Object.fromEntries(Object.entries(x).map(([id, gs]) => [id, Array.from(gs).filter((y) => y !== p.guest)]))); // those units left the line
                setReceivedText('');
                key.current = null;
                setClosedAt(p.closed_at);
                setView(p.closed ? 'done' : 'split');
            },
            onError: (e) => setErrors(Object.values(e)),
            onFinish: () => setPaying(false),
        });
    };

    const place = bill.table ?? 'Takeaway';
    const subtitle = `${place} · ${bill.guest_name}`;

    if (view === 'done') {
        const list = Object.entries(paid).map(([g, p]) => ({ guest: Number(g), ...p })).sort((a, b) => a.guest - b.guest);
        const when = closedAt ? new Date(closedAt).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Jakarta' }) : '';
        return (
            <Dialog open onOpenChange={(o) => !o && onClose()}>
                <DialogContent close={false} style={{ maxWidth: 'min(520px, calc(100% - 2rem))' }} className="pos-touch top-[60px] max-h-[calc(100dvh-76px)] translate-y-0 gap-5 overflow-y-auto rounded-[28px] p-7">
                    <div className="flex flex-col items-center gap-2 text-center">
                        <span className="grid size-16 place-items-center rounded-full bg-success-soft text-success"><CheckCircleIcon size={24} /></span>
                        <DialogTitle className="text-h3">{place} bill is paid</DialogTitle>
                        <DialogDescription className="text-body text-muted-foreground">{formatRupiah(list.reduce((n, p) => n + p.total, 0))} in {list.length} payments{when && ` · bill closed at ${when}`}</DialogDescription>
                    </div>
                    <div className="flex flex-col rounded-[20px] border px-4 py-1">
                        {list.map((p, i) => (
                            <div key={p.guest} className={cn('flex items-center gap-3 py-2.5', i > 0 && 'border-t')}>
                                <GuestDot n={p.guest} />
                                <span className="min-w-0 flex-1 text-body-strong [overflow-wrap:anywhere]">{label(p.guest)}</span>
                                <Money amount={p.total} className="text-body" />
                                <Reprint guest={label(p.guest)} paymentId={p.payment_id}><Badge tone="success" size="sm">Paid · {p.method ?? 'Cash'}</Badge></Reprint>
                            </div>
                        ))}
                    </div>
                    <div className="flex gap-2.5">
                        <Button variant="outline" className="flex-1" asChild><Link href={`/bills/${bill.id}/receipts?print=1`}><PrinterIcon /> Print all receipts ({list.length})</Link></Button>
                        <Button className="flex-1" onClick={onClose}>Done</Button>
                    </div>
                </DialogContent>
            </Dialog>
        );
    }

    if (typeof view === 'object') {
        const g = view.pay;
        const mine = mode === 'equal' ? [] : unpaid.filter((u) => guestOf(u) === g);
        const q = mode === 'equal' ? null : quoteOf(mine);
        const due = owed(g);
        const quick = [...new Set([Math.ceil(due / 10000) * 10000, Math.ceil(due / 50000) * 50000, Math.ceil(due / 50000) * 50000 + 50000])].filter((n) => n !== due);
        return (
            <PosDialog onOpenChange={(o) => !o && onClose()} width={860} title={`Pay ${label(g)}`} subtitle={`${mode === 'equal' ? 'Split equally' : 'Split by item'} · ${place} · ${Object.keys(paid).length} of ${parts} paid`}
                back={<IconButton variant="outline" icon={<ChevronLeftIcon />} aria-label="Back to split" onClick={() => { setView('split'); setErrors([]); }} />}>
                <div className="flex gap-6">
                    <div className="flex w-[260px] shrink-0 flex-col gap-2.5 self-start rounded-[20px] bg-secondary p-5">
                        <span className="text-body text-subtle-foreground [overflow-wrap:anywhere]">{label(g)} pays</span>
                        <Money amount={due} className="text-[32px] leading-[48px] font-bold" />
                        <hr className="border-border" />
                        {q ? (
                            <>
                                {mine.map((u) => <Row key={`${u.line.id}-${u.i}`} label={<>{u.line.name} ({nth(u)}){u.line.bundle_name && <span className="block text-caption text-muted-foreground">{u.line.bundle_name}</span>}</>} amount={u.line.unit_price} />)}
                                {q.promo > 0 && <Row label="Promo discounts" amount={-q.promo} signed />}
                                {q.service > 0 && <Row label={`Service ${rates.service}%`} amount={q.service} />}
                                {quoteTaxRows(q, rates).map((t) => <Row key={t.label} label={t.label} amount={t.amount} />)}
                                {q.rounding !== 0 && <Row label="Rounding" amount={q.rounding} signed />}
                            </>
                        ) : (
                            <Row label={`Share ${g} of ${parts}`} amount={due} />
                        )}
                    </div>
                    <div className="flex min-w-0 flex-1 flex-col gap-4">
                        <span className="text-body-strong">Payment method</span>
                        <div role="radiogroup" aria-label="Payment method" className="grid grid-cols-3 gap-3">
                            <SoonTile label="QRIS" onSelect={qrisUrl && mode === 'item' ? () => { touch(); setMethod('qris'); } : undefined} selected={method === 'qris'} />
                            <button role="radio" aria-checked={method === 'cash'} onClick={() => { touch(); setMethod('cash'); }} className={cn('relative flex flex-col items-start gap-2 rounded-lg p-4 text-left outline-none focus-visible:ring-3 focus-visible:ring-ring/30', method === 'cash' ? 'border-2 border-primary bg-accent' : 'border bg-card')}>
                                <span className="grid size-10 place-items-center rounded-full bg-success-soft text-success"><BanknoteIcon size={20} /></span>
                                <span className="text-body-strong">Cash</span>
                                <span className="text-caption text-muted-foreground">Count change</span>
                                {method === 'cash' && <span className="absolute top-3 right-3 grid size-5 place-items-center rounded-full bg-primary text-primary-foreground"><CheckIcon className="size-3 stroke-[2.6]" /></span>}
                            </button>
                            <SoonTile label="Debit" />
                        </div>
                        {method === 'qris' && qrisUrl ? <QrisPanel url={qrisUrl} total={due} /> : <>
                        <Input size="lg" label="Amount received" inputMode="numeric" value={receivedText ? formatRupiah(received) : ''} placeholder="Rp 0"
                            error={receivedText !== '' && received < due ? 'Less than the total' : undefined}
                            onChange={(e) => { touch(); setReceivedText(e.target.value.replace(/\D/g, '').replace(/^0+/, '')); }} />
                        <div className="flex flex-wrap gap-2">
                            {[['Exact', due], ...quick.map((n) => [formatRupiah(n), n])].map(([label, n]) => (
                                <Button key={label} size="sm" variant="secondary" onClick={() => { touch(); setReceivedText(String(n)); }}>{label}</Button>
                            ))}
                        </div>
                        <div className="flex items-center justify-between rounded-lg bg-success-soft p-4 text-success">
                            <span className="text-body-strong">Change</span>
                            <Money amount={Math.max(0, received - due)} className="text-h2" />
                        </div>
                        </>}
                    </div>
                </div>
                {errors.length > 0 && <div role="alert" className="rounded-lg bg-destructive/10 p-3 text-body-sm text-destructive">{errors.map((e) => <p key={e}>{e}</p>)}</div>}
                <div className="flex justify-end gap-2.5">
                    <Button variant="secondary" onClick={() => { setView('split'); setErrors([]); }}><ChevronLeftIcon /> Back to split</Button>
                    {method === 'qris' && <Button variant="secondary" onClick={() => { touch(); setMethod('cash'); }}>Cancel</Button>}
                    <Button disabled={paying || (method === 'cash' && received < due)} loading={paying} onClick={() => confirm(g, mine, due)}><CheckIcon /> {method === 'qris' ? 'Payment received' : `Confirm · ${label(g)} paid`}</Button>
                </div>
            </PosDialog>
        );
    }

    const openPay = (g: number) => { setMethod('cash'); touch(); setReceivedText(''); setErrors([]); setView({ pay: g }); };
    const action = (g: number) => paid[g]
        ? <Reprint guest={label(g)} paymentId={paid[g].payment_id}>{mode === 'equal' ? <Badge tone="success" size="md">Paid</Badge> : <Badge tone="success" size="sm">Paid · {paid[g].method ?? 'Cash'}</Badge>}</Reprint>
        : <Button size="sm" variant={g === next ? 'primary' : 'outline'} disabled={g !== next && mode === 'equal'} aria-label={`Pay ${label(g)}`} onClick={() => openPay(g)}>Pay</Button>;

    const printButton = (g: number) => paid[g] && (
        <Button variant="outline" size="sm" data-split-print className="h-auto min-h-[26px] w-full whitespace-normal [overflow-wrap:anywhere] max-xl:min-h-10" onClick={() => void printReceiptInFrame(paid[g].payment_id)}><PrinterIcon /> Print {label(g)}&apos;s receipt</Button>
    );

    const endRename = (keep: boolean) => {
        if (!renaming) return;
        if (!keep) setNames({ ...names, [renaming.g]: renaming.before });
        refocus.current = renaming.g;
        setRenaming(null);
    };
    // Escape while renaming cancels the edit only; closing the dialog would lose the assignments and unpaid names.
    const onEscape = (e: KeyboardEvent) => {
        if (!renaming) return;
        e.preventDefault();
        endRename(false);
    };
    // Input and button share one height, so the Pay buttons stay put when the edit ends.
    // The name is saved with the payment, so a paid guest keeps theirs.
    const guestName = (g: number) => paid[g] ? <p className="text-body-strong [overflow-wrap:anywhere]">{label(g)}</p> : renaming?.g === g ? (
        <Input autoFocus aria-label={`Guest ${g} name`} placeholder={`Guest ${g}`} maxLength={40} value={names[g] ?? ''} className="relative -my-2.5 block h-10 w-full"
            onChange={(e) => setNames({ ...names, [g]: e.target.value })} onBlur={() => setRenaming(null)} onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); endRename(true); } }} />
    ) : (
        <button type="button" aria-label={`Rename ${label(g)}`} onClick={() => setRenaming({ g, before: names[g] ?? '' })} className="relative -my-2.5 flex h-10 max-w-full items-center gap-1.5 rounded-md text-left text-body-strong outline-none focus-visible:ring-3 focus-visible:ring-ring/30"
            ref={(el) => { if (el && refocus.current === g) { refocus.current = null; el.focus(); } }}>
            <span className="truncate">{label(g)}</span><span data-split-rename className="shrink-0 text-muted-foreground"><EditIcon className="size-3.5" /></span>
        </button>
    );

    const stepper = (
        <div className="flex items-center gap-3">
            <span className="text-body-strong">{mode === 'equal' ? 'Parts' : 'Guests'}</span>
            <QuantityStepper size="md" value={parts} min={Math.max(2, bill.split?.parts ?? 2)} max={10} itemLabel="guest" className="max-xl:h-11 max-xl:[&_button]:size-10" disabled={locked} onChange={changeParts} />
        </div>
    );
    const footer = (
        <div className="flex items-center justify-end gap-2.5">
            {mode === 'item' && rates.rounding > 1 && <p className="mr-auto text-caption text-muted-foreground">Each guest&apos;s total is rounded separately.</p>}
            <Button variant="secondary" onClick={onClose}>Close</Button>
            {next !== undefined && (
                <Button className="h-auto min-h-[38px] min-w-0 shrink whitespace-normal [overflow-wrap:anywhere] max-md:min-h-10" disabled={mode === 'item' && unassigned > 0} onClick={() => openPay(next)}>{mode === 'equal' && next === parts ? 'Pay remaining' : `Pay ${label(next)} ·`} {formatRupiah(owed(next))} <ArrowRightIcon /></Button>
            )}
        </div>
    );

    if (mode === 'equal') {
        return (
            <PosDialog onEscapeKeyDown={onEscape} onOpenChange={(o) => !o && onClose()} width={640} title="Split bill" subtitle={`${subtitle} · Total ${formatRupiah(billTotal)}`}>
                <div className="flex items-center gap-4"><span className="flex-1" />{stepper}</div>
                {guests.map((g) => (
                    <div key={g} className="flex flex-wrap items-center gap-3.5 rounded-[20px] border bg-card p-4">
                        <GuestDot n={g} size={42} soft />
                        <div className="min-w-0 flex-1">
                            {guestName(g)}
                            <p className="text-caption text-muted-foreground">{paid[g] ? `Paid with ${paid[g].method ?? 'Cash'}` : 'Not paid yet'}</p>
                        </div>
                        <Money amount={amountOf(g)} className="text-price" />
                        {action(g)}
                        {printButton(g)}
                    </div>
                ))}
                <div className="flex w-[240px] flex-col gap-2">
                    <div className="flex justify-between text-body-sm"><span className="text-subtle-foreground">Paid {Object.keys(paid).length} of {parts}</span><span className="font-semibold tabular-nums">{formatRupiah(taken)} / {formatRupiah(equalTotal)}</span></div>
                    <div role="progressbar" aria-label="Paid" aria-valuemin={0} aria-valuemax={equalTotal} aria-valuenow={taken} className="h-2 overflow-hidden rounded-full bg-secondary"><div className="h-full rounded-full bg-success" style={{ width: `${equalTotal ? (taken / equalTotal) * 100 : 0}%` }} /></div>
                </div>
                {footer}
            </PosDialog>
        );
    }

    return (
        <PosDialog onEscapeKeyDown={onEscape} onOpenChange={(o) => !o && onClose()} width={900} title="Split bill" subtitle={`${subtitle} · Total ${formatRupiah(billTotal)}`}>
            <div className="flex items-center gap-4"><span className="flex-1" />{stepper}</div>
            <div className="flex items-start gap-5">
                <div className="flex min-w-0 flex-1 flex-col rounded-[20px] border bg-card px-4 py-1">
                    <div className="flex items-center gap-3 py-2.5 text-overline font-medium text-muted-foreground"><span className="flex-1">Item</span><span>Assign to guest</span></div>
                    {units.map((u) => (
                        <div key={`${u.line.id}-${u.i}`} className="flex items-center gap-3 border-t py-2.5">
                            <MenuPhoto {...photos[u.line.menu_item_id]} className="size-10 rounded-xl" />
                            <div className="min-w-0 flex-1">
                                <p className="text-body-strong">{u.line.name}</p>
                                <p className="text-caption text-muted-foreground">{nth(u)} · {formatRupiah(u.line.unit_price)}{u.line.bundle_name && ` · ${u.line.bundle_name}`}</p>
                            </div>
                            <div className="flex gap-1.5">
                                {guests.map((g) => (
                                    <button key={g} type="button" aria-pressed={guestOf(u) === g} aria-label={`Assign ${u.line.name} (${nth(u)}) to Guest ${g}`} disabled={isPaid(u) || !!paid[g]}
                                        onClick={() => assignTo(u, g)}
                                        className={cn('grid size-8 max-xl:size-10 place-items-center rounded-full text-xs font-semibold outline-none focus-visible:ring-3 focus-visible:ring-ring/30 disabled:cursor-default',
                                            guestOf(u) === g ? 'bg-primary text-primary-foreground' : 'border border-input bg-card text-muted-foreground')}>{g}</button>
                                ))}
                            </div>
                        </div>
                    ))}
                </div>
                <div className="flex w-[300px] shrink-0 flex-col gap-3">
                    {guests.map((g) => {
                        const n = units.filter((u) => guestOf(u) === g).length;
                        const cur = g === next;
                        return (
                            <div key={g} className={cn('flex flex-col gap-2.5 rounded-[20px] p-4', cur ? 'border-2 border-primary bg-accent' : 'border bg-card')}>
                                <div className="flex items-center gap-2.5">
                                    <GuestDot n={g} />
                                    <div className="min-w-0 flex-1">
                                        {guestName(g)}
                                        <p className="text-caption text-muted-foreground">{n} {n === 1 ? 'item' : 'items'} · incl. {rates.tax_included ? 'PPN' : 'tax'} {rates.tax}%</p>
                                    </div>
                                </div>
                                <div className="flex items-center justify-between">
                                    <Money amount={amountOf(g)} className="text-h4" />
                                    {paid[g] || n > 0 ? action(g) : <span className="text-caption text-muted-foreground">No items</span>}
                                </div>
                                {printButton(g)}
                            </div>
                        );
                    })}
                </div>
            </div>
            {unassigned === 0
                ? <Notice tone="success">All {units.length} items are assigned · {guests.filter((g) => amountOf(g) > 0).map((g) => formatRupiah(amountOf(g))).join(' + ')} = {formatRupiah(billTotal)}</Notice>
                : <Notice tone="warning">{unassigned} {unassigned === 1 ? 'item is' : 'items are'} not assigned to a guest yet</Notice>}
            {errors.length > 0 && <div role="alert" className="rounded-lg bg-destructive/10 p-3 text-body-sm text-destructive">{errors.map((e) => <p key={e}>{e}</p>)}</div>}
            {footer}
        </PosDialog>
    );
}

/** The "Paid" badge: tap to print that guest's receipt again. */
function Reprint({ guest, paymentId, children }: { guest: string; paymentId: number; children: ReactNode }) {
    return <button type="button" aria-label={`Reprint ${guest}'s receipt`} onClick={() => void printReceiptInFrame(paymentId)} className="inline-flex items-center rounded-full outline-none focus-visible:ring-3 focus-visible:ring-ring/30 max-xl:min-h-10">{children}</button>;
}

function GuestDot({ n, size = 32, soft }: { n: number; size?: number; soft?: boolean }) {
    return <span aria-hidden style={{ width: size, height: size }} className={cn('grid shrink-0 place-items-center rounded-full font-semibold', soft ? 'bg-accent text-[15px] text-link' : 'bg-primary text-xs text-primary-foreground')}>{n}</span>;
}

function Notice({ tone, children }: { tone: 'success' | 'warning'; children: ReactNode }) {
    return (
        <div role="status" className={cn('flex items-center gap-2.5 rounded-xl p-3 text-body-sm', tone === 'success' ? 'bg-success-soft text-success' : 'bg-warning-soft text-warning')}>
            <CheckCircleIcon size={16} className="shrink-0" /> <span>{children}</span>
        </div>
    );
}

function Row({ label, amount, signed }: { label: ReactNode; amount: number; signed?: boolean }) {
    return (
        <div className="flex items-center justify-between gap-2 text-body">
            <span>{label}</span>
            <span className="tabular-nums">{signed && amount > 0 ? '+' : signed && amount < 0 ? '−' : ''}{formatRupiah(Math.abs(amount))}</span>
        </div>
    );
}
