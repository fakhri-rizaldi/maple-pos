import { Link, router } from '@inertiajs/react';
import { useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { ArrowRightIcon, BanknoteIcon, CheckCircleIcon, CheckIcon, ChevronLeftIcon, PrinterIcon } from '@/components/icons';
import { IconButton } from '@/components/maple/icon-button';
import { Money } from '@/components/maple/money';
import { QuantityStepper } from '@/components/maple/quantity-stepper';
import { SoonTile } from '@/components/pos/soon-method';
import { PosDialog } from '@/components/pos/pos-panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Tabs } from '@/components/ui/tabs';
import { formatRupiah, quote } from '@/lib/money';
import { cn, uuid } from '@/lib/utils';
import type { OpenBill, OrderCardLine, Rates } from '@/types/pos';

type Part = { payment_id: number; total: number };
type View = 'split' | 'done' | { pay: number };

/**
 * Split a dine-in bill between guests, cash only. By item: every line goes whole to one guest. Equally: total ÷ guests, the last guest takes the
 * remainder. Each guest pays in turn (a normal payment each) and the dialog stays open; the server fixes the mode and number of guests with the first
 * payment, rejects discounts from then on, and never takes more than the balance. `bill` is the live bill, or the last copy of it once it has closed.
 */
export function SplitDialog({ bill, rates, photos, onClose }: { bill: OpenBill; rates: Rates; photos: Record<number, string | null>; onClose: () => void }) {
    const [mode, setMode] = useState<'item' | 'equal'>(bill.split?.mode === 'equal' ? 'equal' : 'item');
    const [parts, setParts] = useState(bill.split?.parts ?? 2);
    const [assign, setAssign] = useState<Record<number, number>>({});
    const [paid, setPaid] = useState<Record<number, Part>>(Object.fromEntries((bill.split?.paid ?? []).map((p) => [p.guest, p])));
    const [doneLines, setDoneLines] = useState<Record<number, number>>({});
    const [view, setView] = useState<View>('split');
    const [closedAt, setClosedAt] = useState<string | null>(null);
    const [paying, setPaying] = useState(false);
    const [errors, setErrors] = useState<string[]>([]);
    const [receivedText, setReceivedText] = useState('');
    const key = useRef<string | null>(null);
    const locked = (bill.split !== null) || Object.keys(paid).length > 0; // the first payment fixes the mode and the guests

    const lines = bill.orders.flatMap((o) => o.lines);
    const guestOfPayment = Object.fromEntries(Object.entries(paid).map(([g, p]) => [p.payment_id, Number(g)]));
    const isPaid = (l: OrderCardLine) => l.payment_id !== null || doneLines[l.id] !== undefined;
    const guestOf = (l: OrderCardLine) => (l.payment_id !== null ? guestOfPayment[l.payment_id] : (doneLines[l.id] ?? assign[l.id]));
    const unpaid = lines.filter((l) => !isPaid(l));
    const caption = (l: OrderCardLine) => {
        if (l.qty > 1) return `${l.qty} × ${formatRupiah(l.unit_price)}`;
        const same = lines.filter((x) => x.name === l.name && x.unit_price === l.unit_price && x.qty === 1);
        return `${same.indexOf(l) + 1} of ${same.length} · ${formatRupiah(l.unit_price)}`;
    };
    const quoteOf = (ls: OrderCardLine[]) => quote(ls.map((l) => ({ amount: l.qty * l.unit_price, discount: 0 })), null, rates);
    const itemsOf = (ls: OrderCardLine[]) => ls.reduce((n, l) => n + l.qty, 0);
    const guests = Array.from({ length: parts }, (_, i) => i + 1);

    const equalTotal = bill.split?.total ?? quoteOf(unpaid).total;
    const share = (g: number) => (g === parts ? equalTotal - Math.floor(equalTotal / parts) * (parts - 1) : Math.floor(equalTotal / parts));
    const owed = (g: number) => (mode === 'equal' ? share(g) : quoteOf(unpaid.filter((l) => assign[l.id] === g)).total);
    const amountOf = (g: number) => paid[g]?.total ?? owed(g);
    const next = guests.find((g) => !paid[g] && (mode === 'equal' || unpaid.some((l) => assign[l.id] === g)));
    const unassigned = unpaid.filter((l) => !assign[l.id] || assign[l.id] > parts).length;
    const billTotal = mode === 'equal' ? equalTotal : guests.reduce((n, g) => n + amountOf(g), 0);

    const changeParts = (n: number) => { setParts(n); setAssign(Object.fromEntries(Object.entries(assign).filter(([, g]) => g <= n))); };
    const received = Number(receivedText || 0);
    const touch = () => (key.current = null);

    const confirm = (g: number, lineIds: number[], due: number) => {
        if (received < due) return setErrors(['Cash received is less than the total']);
        key.current ??= uuid();
        setPaying(true);
        setErrors([]);
        const body = mode === 'equal'
            ? { idempotency_key: key.current, parts, received }
            : { idempotency_key: key.current, line_ids: lineIds, line_discounts: [], bill_discount: null, received, split: { guest: g, parts } };
        router.post(mode === 'equal' ? `/bills/${bill.id}/shares` : `/bills/${bill.id}/payments`, body, {
            preserveScroll: true, preserveState: true,
            onSuccess: (page) => {
                const p = page.flash.split_paid as { payment_id: number; guest: number; total: number; closed: boolean; closed_at: string | null } | undefined;
                if (!p) return;
                setPaid((x) => ({ ...x, [p.guest]: { payment_id: p.payment_id, total: p.total } }));
                setDoneLines((x) => ({ ...x, ...Object.fromEntries(lineIds.map((id) => [id, p.guest])) }));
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
                <DialogContent close={false} style={{ maxWidth: 520 }} className="top-[60px] max-h-[calc(100dvh-76px)] translate-y-0 gap-5 overflow-y-auto rounded-[28px] p-7">
                    <div className="flex flex-col items-center gap-2 text-center">
                        <span className="grid size-16 place-items-center rounded-full bg-success-soft text-success"><CheckCircleIcon size={24} /></span>
                        <DialogTitle className="text-h3">{place} bill is paid</DialogTitle>
                        <DialogDescription className="text-body text-muted-foreground">{formatRupiah(list.reduce((n, p) => n + p.total, 0))} in {list.length} payments{when && ` · bill closed at ${when}`}</DialogDescription>
                    </div>
                    <div className="flex flex-col rounded-[20px] border px-4 py-1">
                        {list.map((p, i) => (
                            <div key={p.guest} className={cn('flex items-center gap-3 py-2.5', i > 0 && 'border-t')}>
                                <GuestDot n={p.guest} />
                                <span className="flex-1 text-body-strong">Guest {p.guest}</span>
                                <Money amount={p.total} className="text-body" />
                                <Link href={`/payments/${p.payment_id}/receipt`} aria-label={`Receipt of Guest ${p.guest}`}><Badge tone="success" size="sm">Paid · Cash</Badge></Link>
                            </div>
                        ))}
                    </div>
                    <div className="flex gap-2.5">
                        <Button variant="outline" className="flex-1" asChild><Link href={`/payments/${list[list.length - 1]?.payment_id}/receipt?print=1`}><PrinterIcon /> Print receipt</Link></Button>
                        <Button className="flex-1" onClick={onClose}>Done</Button>
                    </div>
                </DialogContent>
            </Dialog>
        );
    }

    if (typeof view === 'object') {
        const g = view.pay;
        const mine = mode === 'equal' ? [] : unpaid.filter((l) => assign[l.id] === g);
        const q = mode === 'equal' ? null : quoteOf(mine);
        const due = owed(g);
        const quick = [...new Set([Math.ceil(due / 10000) * 10000, Math.ceil(due / 50000) * 50000, Math.ceil(due / 50000) * 50000 + 50000])].filter((n) => n !== due);
        return (
            <PosDialog onOpenChange={(o) => !o && onClose()} width={860} title={`Pay Guest ${g}`} subtitle={`${mode === 'equal' ? 'Split equally' : 'Split by item'} · ${place} · ${Object.keys(paid).length} of ${parts} paid`}
                back={<IconButton variant="outline" icon={<ChevronLeftIcon />} aria-label="Back to split" onClick={() => { setView('split'); setErrors([]); }} />}>
                <div className="flex gap-6">
                    <div className="flex w-[260px] shrink-0 flex-col gap-2.5 self-start rounded-[20px] bg-secondary p-5">
                        <span className="text-body text-subtle-foreground">Guest {g} pays</span>
                        <Money amount={due} className="text-[32px] leading-[48px] font-bold" />
                        <hr className="border-border" />
                        {q ? (
                            <>
                                {mine.map((l) => <Row key={l.id} label={`${l.name}${l.qty === 1 ? ` (${caption(l).split(' · ')[0]})` : ''}`} amount={l.qty * l.unit_price} />)}
                                {q.service > 0 && <Row label={`Service ${rates.service}%`} amount={q.service} />}
                                <Row label={`Tax ${rates.tax}%`} amount={q.tax} />
                                {q.rounding !== 0 && <Row label="Rounding" amount={q.rounding} signed />}
                            </>
                        ) : (
                            <Row label={`Share ${g} of ${parts}`} amount={due} />
                        )}
                    </div>
                    <div className="flex min-w-0 flex-1 flex-col gap-4">
                        <span className="text-body-strong">Payment method</span>
                        <div role="radiogroup" aria-label="Payment method" className="grid grid-cols-3 gap-3">
                            <SoonTile label="QRIS" />
                            <button role="radio" aria-checked className="relative flex flex-col items-start gap-2 rounded-lg border-2 border-primary bg-accent p-4 text-left outline-none focus-visible:ring-3 focus-visible:ring-ring/30">
                                <span className="grid size-10 place-items-center rounded-full bg-success-soft text-success"><BanknoteIcon size={20} /></span>
                                <span className="text-body-strong">Cash</span>
                                <span className="text-caption text-muted-foreground">Count change</span>
                                <span className="absolute top-3 right-3 grid size-5 place-items-center rounded-full bg-primary text-primary-foreground"><CheckIcon className="size-3 stroke-[2.6]" /></span>
                            </button>
                            <SoonTile label="Debit" />
                        </div>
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
                    </div>
                </div>
                {errors.length > 0 && <div role="alert" className="rounded-lg bg-destructive/10 p-3 text-body-sm text-destructive">{errors.map((e) => <p key={e}>{e}</p>)}</div>}
                <div className="flex justify-end gap-2.5">
                    <Button variant="secondary" onClick={() => { setView('split'); setErrors([]); }}><ChevronLeftIcon /> Back to split</Button>
                    <Button disabled={paying || received < due} loading={paying} onClick={() => confirm(g, mine.map((l) => l.id), due)}><CheckIcon /> Confirm · Guest {g} paid</Button>
                </div>
            </PosDialog>
        );
    }

    const openPay = (g: number) => { touch(); setReceivedText(''); setErrors([]); setView({ pay: g }); };
    const action = (g: number) => paid[g]
        ? <Badge tone="success" size="sm">Paid · Cash</Badge>
        : <Button size="sm" variant={g === next ? 'primary' : 'outline'} disabled={g !== next && mode === 'equal'} aria-label={`Pay Guest ${g}`} onClick={() => openPay(g)}>Pay</Button>;

    const stepper = (
        <div className="flex items-center gap-3">
            <span className="text-body-strong">Guests</span>
            <QuantityStepper size="md" value={parts} min={2} max={10} itemLabel="guest" disabled={locked} onChange={changeParts} />
        </div>
    );
    const tabs = (
        <Tabs variant="segmented" label="Split by" value={mode} onValueChange={(v) => setMode(v as 'item' | 'equal')}
            items={[{ value: 'equal', label: 'Split equally', disabled: locked && mode !== 'equal' }, { value: 'item', label: 'By item', disabled: locked && mode !== 'item' }]} />
    );
    const footer = (
        <div className="flex items-center justify-end gap-2.5">
            {mode === 'item' && <p className="mr-auto text-caption text-muted-foreground">Each guest&apos;s total is rounded separately.</p>}
            <Button variant="secondary" onClick={onClose}>Close</Button>
            {next !== undefined && (
                <Button disabled={mode === 'item' && unassigned > 0} onClick={() => openPay(next)}>Pay Guest {next} · {formatRupiah(owed(next))} <ArrowRightIcon /></Button>
            )}
        </div>
    );

    if (mode === 'equal') {
        const sum = Object.values(paid).reduce((n, p) => n + p.total, 0);
        return (
            <PosDialog onOpenChange={(o) => !o && onClose()} width={640} title="Split bill" subtitle={`${subtitle} · Total ${formatRupiah(billTotal)}`}>
                <div className="flex items-center gap-4">{tabs}<span className="flex-1" />{stepper}</div>
                {guests.map((g) => (
                    <div key={g} className="flex items-center gap-3.5 rounded-[20px] border bg-card p-4">
                        <GuestDot n={g} size={42} />
                        <div className="flex-1">
                            <p className="text-body-strong">Guest {g}</p>
                            <p className="text-caption text-muted-foreground">{paid[g] ? 'Paid with Cash' : 'Not paid yet'}</p>
                        </div>
                        <Money amount={amountOf(g)} className="text-price" />
                        {action(g)}
                    </div>
                ))}
                <div className="flex flex-col gap-2">
                    <div className="flex justify-between text-body-sm"><span className="text-body-strong">Paid {Object.keys(paid).length} of {parts}</span><span className="text-muted-foreground tabular-nums">{formatRupiah(sum)} / {formatRupiah(equalTotal)}</span></div>
                    <div role="progressbar" aria-label="Paid" aria-valuemin={0} aria-valuemax={equalTotal} aria-valuenow={sum} className="h-2 overflow-hidden rounded-full bg-secondary"><div className="h-full rounded-full bg-success" style={{ width: `${equalTotal ? (sum / equalTotal) * 100 : 0}%` }} /></div>
                </div>
                {footer}
            </PosDialog>
        );
    }

    return (
        <PosDialog onOpenChange={(o) => !o && onClose()} width={900} title="Split bill" subtitle={`${subtitle} · Total ${formatRupiah(billTotal)}`}>
            <div className="flex items-center gap-4">{tabs}<span className="flex-1" />{stepper}</div>
            <div className="flex items-start gap-5">
                <div className="flex min-w-0 flex-1 flex-col rounded-[20px] border bg-card px-4 py-1">
                    <div className="flex items-center gap-3 py-2.5 text-overline font-medium tracking-[0.06em] text-muted-foreground uppercase"><span className="flex-1">Item</span><span>Assign to guest</span></div>
                    {lines.map((l) => (
                        <div key={l.id} className="flex items-center gap-3 border-t py-2.5">
                            {photos[l.menu_item_id] ? <img src={photos[l.menu_item_id]!} alt="" className="size-10 shrink-0 rounded-xl object-cover" /> : <span aria-hidden className="size-10 shrink-0 rounded-xl bg-secondary" />}
                            <div className="min-w-0 flex-1">
                                <p className="text-body-strong">{l.name}</p>
                                <p className="text-caption text-muted-foreground">{caption(l)}</p>
                            </div>
                            <div className="flex gap-1.5">
                                {guests.map((g) => (
                                    <button key={g} type="button" aria-pressed={guestOf(l) === g} aria-label={`Assign ${l.name} (${caption(l).split(' · ')[0]}) to Guest ${g}`} disabled={isPaid(l)}
                                        onClick={() => setAssign({ ...assign, [l.id]: g })}
                                        className={cn('grid size-8 place-items-center rounded-full text-xs font-semibold outline-none focus-visible:ring-3 focus-visible:ring-ring/30 disabled:cursor-default',
                                            guestOf(l) === g ? 'bg-primary text-primary-foreground' : 'border border-input bg-card text-muted-foreground')}>{g}</button>
                                ))}
                            </div>
                        </div>
                    ))}
                </div>
                <div className="flex w-[300px] shrink-0 flex-col gap-3">
                    {guests.map((g) => {
                        const mine = unpaid.filter((l) => assign[l.id] === g);
                        const cur = g === next;
                        const n = paid[g] ? itemsOf(lines.filter((l) => guestOf(l) === g)) : itemsOf(mine);
                        return (
                            <div key={g} className={cn('flex flex-col gap-2.5 rounded-[20px] p-4', cur ? 'border-2 border-primary bg-accent' : 'border bg-card')}>
                                <div className="flex items-center gap-2.5">
                                    <GuestDot n={g} />
                                    <div className="flex-1">
                                        <p className="text-body-strong">Guest {g}</p>
                                        <p className="text-caption text-muted-foreground">{n} {n === 1 ? 'item' : 'items'} · incl. tax {rates.tax}%</p>
                                    </div>
                                </div>
                                <div className="flex items-center justify-between">
                                    <Money amount={amountOf(g)} className="text-h4" />
                                    {paid[g] || mine.length > 0 ? action(g) : <span className="text-caption text-muted-foreground">No items</span>}
                                </div>
                            </div>
                        );
                    })}
                </div>
            </div>
            {unassigned === 0
                ? <Notice tone="success">All {itemsOf(lines)} items are assigned · {guests.filter((g) => amountOf(g) > 0).map((g) => formatRupiah(amountOf(g))).join(' + ')} = {formatRupiah(billTotal)}</Notice>
                : <Notice tone="warning">{unassigned} {unassigned === 1 ? 'item is' : 'items are'} not assigned to a guest yet</Notice>}
            {errors.length > 0 && <div role="alert" className="rounded-lg bg-destructive/10 p-3 text-body-sm text-destructive">{errors.map((e) => <p key={e}>{e}</p>)}</div>}
            {footer}
        </PosDialog>
    );
}

function GuestDot({ n, size = 32 }: { n: number; size?: number }) {
    return <span aria-hidden style={{ width: size, height: size }} className="grid shrink-0 place-items-center rounded-full bg-primary text-xs font-semibold text-primary-foreground">{n}</span>;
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
