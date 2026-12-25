import { router, usePage } from '@inertiajs/react';
import { BanknoteIcon, CheckIcon, SplitIcon } from '@/components/icons';
import { useId, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { Money } from '@/components/maple/money';
import type { PaidTakeaway } from '@/components/pos/pickup-dialog';
import { QrisPanel, SoonRow, SoonTile } from '@/components/pos/soon-method';
import { PosDialog } from '@/components/pos/pos-panel';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { SegmentedToggle } from '@/components/ui/segmented-toggle';
import { Switch } from '@/components/ui/switch';
import { formatRupiah, lineDiscount, quote, quoteTaxRows } from '@/lib/money';
import { printAfterPayment, printKitchenTickets } from '@/lib/printer';
import { cn, uuid } from '@/lib/utils';
import type { OpenBill, Rates } from '@/types/pos';

type Mode = 'amount' | 'percent';
/** A discount field: its type and value. */
type Field = { type: Mode; value: number } | null;

/** What the field reads in the current Rp / % mode: the same discount converted, % with up to 2 decimals. */
const show = (f: Field, mode: Mode, base: number, rupiah: number | null) =>
    !f ? '' : f.type === mode ? String(f.value) : mode === 'amount' ? String(rupiah ?? '') : base > 0 ? String(Math.round((f.value / base) * 10000) / 100) : '0';

const HINT = 'Pick Rp or % in the Discount header. Max 100% or the price; nothing goes below Rp 0 (checked on screen and on the server).';

/** Payment of an open bill. Cashiers who can give discounts get the item-by-item table; the others get the recap. Cash is the only method switched on; QRIS and Debit show as coming soon. */
export function PaymentDialog({ bill, rates, onClose, onPaidTakeaway, onSplit, onPayLater }: { bill: OpenBill; rates: Rates; onClose: () => void; onPaidTakeaway: (p: PaidTakeaway) => void; onSplit: () => void; onPayLater?: () => void }) {
    const qrisUrl = usePage<{ qris_url?: string | null }>().props.qris_url;
    const canDiscount = usePage().props.auth.user.permissions.includes('pos.discount');
    const lines = bill.orders.flatMap((o) => o.lines).filter((l) => !l.paid);
    const canSplit = bill.type === 'dine_in' && lines.reduce((n, l) => n + l.qty, 0) > 1;
    const [mode, setMode] = useState<Mode>('amount'); // one Rp / % mode for every discount field
    const [fields, setFields] = useState<Record<number, Field>>({}); // edits only: an untouched line follows the live bill (its stored promo)
    const [billField, setBillField] = useState<Field>(null);
    const [receivedText, setReceivedText] = useState('');
    const [method, setMethod] = useState<'cash' | 'qris' | null>('cash');
    const [paying, setPaying] = useState(false);
    const [errors, setErrors] = useState<string[]>([]);
    const key = useRef<string | null>(null);
    const touch = () => (key.current = null); // any change is a new payment; a retry of the same one reuses its key

    const rows = lines.map((l) => {
        const amount = l.qty * l.unit_price;
        const f: Field = l.id in fields ? fields[l.id] : l.promo && l.discount_type ? { type: l.discount_type, value: l.discount_value } : null;
        const stored = !!f && !!l.promo && f.type === l.discount_type && f.value === l.discount_value; // same rule as the server: equal to the stored promo keeps its rupiah
        const discount = !f ? 0 : stored ? l.discount_amount : lineDiscount(amount, f);
        return { line: l, amount, f, stored, discount };
    });
    const paid = rows;
    const sub = rows.reduce((n, r) => n + r.amount - (r.discount ?? 0), 0);
    const billD = billField;
    const q = quote(paid.map((r) => ({ amount: r.amount, discount: r.discount ?? 0, takeaway: r.line.takeaway ?? false })), billD, bill.type === 'takeaway' && !rates.service_takeaway_orders ? { ...rates, service: 0 } : rates);
    const billBad = q.billDiscount === null;
    const promoSum = rows.reduce((n, r) => n + (r.discount ?? 0), 0);
    const received = Number(receivedText || 0);
    const bad = rows.some((r) => r.discount === null) || billBad;
    const items = lines.reduce((n, l) => n + l.qty, 0);

    const qris = method === 'qris';
    const choose = (m: 'cash' | 'qris') => { touch(); setMethod(m); }; // a different method is a different payment: new idempotency key
    const pay = () => {
        if (method === null) return setErrors(['Choose a payment method']);
        if (method === 'cash' && received < q.total) return setErrors(['Cash received is less than the total']);
        key.current ??= uuid();
        setPaying(true);
        setErrors([]);
        router.post(
            `/bills/${bill.id}/payments`,
            {
                idempotency_key: key.current,
                line_ids: lines.map((l) => l.id),
                line_discounts: paid.map((r) => ({ line_id: r.line.id, type: r.f?.type ?? null, value: r.f?.value ?? 0 })), // untouched promos send their stored type/value
                bill_discount: billD && { type: billD.type, value: billD.value },
                received: qris ? q.total : received,
                method,
            },
            { preserveScroll: true, onSuccess: (page) => { onClose(); const t = page.flash.paid_takeaway as PaidTakeaway | undefined; if (t) { onPaidTakeaway(t); void printAfterPayment(t.payment_id); void printKitchenTickets((page.flash.kitchen_orders as number[] | undefined) ?? []); } }, onError: (e) => setErrors(Object.values(e)), onFinish: () => setPaying(false) },
        );
    };

    const cash = method === 'cash';
    const quick = [...new Set([Math.ceil(q.total / 10000) * 10000, Math.ceil(q.total / 50000) * 50000, Math.ceil(q.total / 50000) * 50000 + 50000])].filter((n) => n !== q.total);
    const amount = (
        <Input size={canDiscount ? 'md' : 'lg'} label="Amount received" inputMode="numeric" value={receivedText ? formatRupiah(received) : ''} placeholder="Rp 0"
            error={receivedText !== '' && received < q.total ? 'Less than the total' : undefined}
            onChange={(e) => { touch(); setReceivedText(e.target.value.replace(/\D/g, '').replace(/^0+/, '')); }} />
    );
    const quickButtons = (
        <div className="flex flex-wrap gap-2">
            {[['Exact', q.total], ...quick.map((n) => [formatRupiah(n), n])].map(([label, n]) => (
                <Button key={label} size="sm" variant="secondary" onClick={() => { touch(); setReceivedText(String(n)); }}>{label}</Button>
            ))}
        </div>
    );
    const change = (
        <div className="flex items-center justify-between rounded-lg bg-success-soft p-4 text-success">
            <span className="text-body-strong">Change</span>
            <Money amount={Math.max(0, received - q.total)} className="text-h2" />
        </div>
    );
    const splitRow = canSplit && (
        <div className="flex items-center gap-3 rounded-lg border px-4 py-3">
            <SplitIcon size={20} className="shrink-0 text-subtle-foreground" />
            <div className="flex-1">
                <p className="text-body-strong">Split bill</p>
                {!canDiscount && <p className="text-caption text-muted-foreground">Pay in parts: by item</p>} {/* no room in the narrow column */}
            </div>
            <Switch aria-label="Split bill" checked={false} onCheckedChange={onSplit} />
        </div>
    );

    return (
        <PosDialog onOpenChange={(o) => !o && onClose()} width={canDiscount ? 780 : 860} title="Payment"
            subtitle={bill.type === 'dine_in' ? `${bill.table} · ${bill.guest_name} · open bill, ${bill.orders.length} ${bill.orders.length === 1 ? 'order' : 'orders'}` : `Takeaway · ${bill.guest_name} · ${items} ${items === 1 ? 'item' : 'items'}`}>
            <div className="flex gap-6">
                {canDiscount ? (
                    <div className="flex min-w-0 flex-1 flex-col gap-2.5">
                        <div className="flex items-center gap-3 text-overline font-medium text-muted-foreground">
                            <span className="flex-1">Item</span><span className="flex w-[160px] items-center justify-between">Discount
                                <SegmentedToggle size="sm" aria-label="Discount type" value={mode}
                                    onValueChange={(m) => { if (m !== mode) setMode(m); }} // display only: fields keep their stored type/value
                                    options={[{ value: 'amount', label: 'Rp' }, { value: 'percent', label: '%' }]} className="-my-2 max-xl:my-0 max-xl:h-10 [&>button]:px-2" /></span><span className="w-[100px] text-right">Total</span>
                        </div>
                        {rows.map((r) => (
                            <div key={r.line.id} className="flex items-center gap-3">
                                <div className="min-w-0 flex-1">
                                    <p className="text-body-strong">{r.line.name}</p>
                                    <p className="text-caption text-muted-foreground">{r.line.qty} × {formatRupiah(r.line.unit_price)}{r.line.bundle_name && ` · ${r.line.bundle_name}`}</p>
                                    {r.stored && <p className="text-caption text-success">Promo · {r.line.promo}</p>}
                                </div>
                                <Cell aria-label={`Discount for ${r.line.name}`} value={show(r.f, mode, r.amount, r.discount)} mode={mode} error={r.discount === null} locked={!!r.line.promo}
                                    onChange={(v) => { touch(); setFields({ ...fields, [r.line.id]: v ? { type: mode, value: Number(v) } : null }); }} />
                                <div className="flex w-[100px] flex-col items-end">
                                    <Money amount={r.amount - (r.discount ?? 0)} className="text-body-strong" />
                                    {!!r.discount && <s className="text-caption text-subtle-foreground">{formatRupiah(r.amount)}</s>}
                                </div>
                            </div>
                        ))}
                        <hr className="border-border" />
                        <Row label="Subtotal" amount={q.subtotal} />
                        <div className="flex items-center gap-3">
                            <div className="flex-1">
                                <p className="text-body-strong">Discount (whole bill)</p>
                                <p className="text-caption text-muted-foreground">Applied after item discounts</p>
                            </div>
                            <Cell aria-label="Discount for the whole bill" value={show(billField, mode, sub, q.billDiscount)} mode={mode} error={billBad} onChange={(v) => { touch(); setBillField(v ? { type: mode, value: Number(v) } : null); }} />
                            <span className="w-[100px] text-right text-body-strong text-success tabular-nums">−{formatRupiah(q.billDiscount ?? 0)}</span>
                        </div>
                        <hr className="border-border" />
                        <Row label="After discount" amount={q.subtotal - (q.billDiscount ?? 0)} />
                        {q.service > 0 && <Row label={`Service ${rates.service}%`} amount={q.service} />}
                        {quoteTaxRows(q, rates).map((t) => <Row key={t.label} label={t.label} amount={t.amount} />)}
                        {q.rounding !== 0 && <Row label="Rounding" amount={q.rounding} signed />}
                        <Row label="Total" amount={q.total} strong />
                        <p className="text-caption text-muted-foreground">{HINT}</p>
                    </div>
                ) : (
                    <div className="flex w-[260px] shrink-0 flex-col gap-2.5 self-start rounded-[20px] bg-secondary p-5">
                        <span className="text-body text-subtle-foreground">Total due</span>
                        <Money amount={q.total} className="text-[32px] leading-[48px] font-bold" />
                        <hr className="border-border" />
                        {rows.map((r) => (
                            <div key={r.line.id} className="flex items-center justify-between gap-2 text-body">
                                <span className="text-subtle-foreground">{r.line.qty}x {r.line.name}{r.line.bundle_name && <span className="block text-caption text-muted-foreground">{r.line.bundle_name}</span>}</span>
                                <Money amount={r.amount} />
                            </div>
                        ))}
                        <Row label="Subtotal" amount={q.subtotal + promoSum} muted />
                        {promoSum > 0 && <Row label="Promo discounts" amount={-promoSum} signed muted />}
                        {q.service > 0 && <Row label={`Service ${rates.service}%`} amount={q.service} muted />}
                        {quoteTaxRows(q, rates).map((t) => <Row key={t.label} label={t.label} amount={t.amount} muted />)}
                        {q.rounding !== 0 && <Row label="Rounding" amount={q.rounding} signed muted />}
                    </div>
                )}

                {canDiscount ? (
                    <div role="radiogroup" aria-label="Payment method" className="flex w-[220px] shrink-0 flex-col gap-2.5">
                        <span className="text-body-strong">Payment method</span>
                        <SoonRow label="QRIS" onSelect={qrisUrl ? () => choose('qris') : undefined} selected={qris} />
                        <button role="radio" aria-checked={cash} onClick={() => choose('cash')}
                            className={cn('flex h-[50px] items-center gap-2.5 rounded-md p-3.5 text-left text-body outline-none focus-visible:ring-3 focus-visible:ring-ring/30', cash ? 'border-2 border-primary bg-accent' : 'border bg-card')}>
                            <span className={cn('size-5 shrink-0 rounded-full bg-card', cash ? 'border-[6px] border-primary' : 'border-[1.5px] border-input')} /> Cash
                        </button>
                        <SoonRow label="Debit" />
                        {cash && <>{amount}{quickButtons}{change}</>}
                        {qris && qrisUrl && <QrisPanel url={qrisUrl} total={q.total} />}
                        {splitRow}
                    </div>
                ) : (
                    <div className="flex min-w-0 flex-1 flex-col gap-4">
                        <span className="text-body-strong">Payment method</span>
                        <div role="radiogroup" aria-label="Payment method" className="grid grid-cols-3 gap-3">
                            <SoonTile label="QRIS" onSelect={qrisUrl ? () => choose('qris') : undefined} selected={qris} />
                            <button role="radio" aria-checked={cash} onClick={() => choose('cash')} className={cn('relative flex flex-col items-start gap-2 rounded-lg p-4 text-left outline-none focus-visible:ring-3 focus-visible:ring-ring/30', cash ? 'border-2 border-primary bg-accent' : 'border bg-card')}>
                                <span className="grid size-10 place-items-center rounded-full bg-success-soft text-success"><BanknoteIcon size={20} /></span>
                                <span className="text-body-strong">Cash</span>
                                <span className="text-caption text-muted-foreground">Count change</span>
                                {cash && <span className="absolute top-3 right-3 grid size-5 place-items-center rounded-full bg-primary text-primary-foreground"><CheckIcon className="size-3 stroke-[2.6]" /></span>}
                            </button>
                            <SoonTile label="Debit" />
                        </div>
                        {qris && qrisUrl ? <QrisPanel url={qrisUrl} total={q.total} /> : <>{amount}{quickButtons}{change}</>}
                        {splitRow}
                    </div>
                )}
            </div>
            {errors.length > 0 && <div role="alert" className="rounded-lg bg-destructive/10 p-3 text-body-sm text-destructive">{errors.map((e) => <p key={e}>{e}</p>)}</div>}
            <div className="flex justify-end gap-2.5">
                <Button variant="secondary" onClick={qris ? () => choose('cash') : onClose}>Cancel</Button>
                <Button disabled={paying || paid.length === 0 || bad} loading={paying} onClick={pay}>
                    <CheckIcon /> {qris ? 'Payment received' : canDiscount ? `Pay ${formatRupiah(q.total)}` : 'Confirm cash payment'}
                </Button>
            </div>
            {onPayLater && <Button variant="link" className="justify-self-start max-xl:min-h-10 sm:justify-self-end" disabled={paying} onClick={onPayLater}>Customer pays later · save to Open bills</Button>}
        </PosDialog>
    );
}

/** Discount field of the table: digits-only text; the Rp / % mode comes from the column header. */
function Cell({ value, mode, onChange, error, locked, 'aria-label': label }: { value: string; mode: Mode; onChange: (v: string) => void; error?: boolean; locked?: boolean; 'aria-label': string }) {
    const capId = useId();
    const modeId = useId();
    const fresh = useRef(false); // an iPad tap collapses the selection after focus: select again on the pointer-up that follows
    const tooBig = mode === 'percent' && Number(value) > 100;
    const shown = mode === 'amount' ? value.replace(/\B(?=(\d{3})+(?!\d))/g, '.') : value;
    return (
        <div className="flex w-[160px] shrink-0 flex-col gap-0.5">
            <div data-invalid={error || undefined}
                className={cn('flex h-9 max-xl:h-10 items-center rounded-sm bg-card px-3 focus-within:ring-3 focus-within:ring-ring/30 data-[invalid]:border-destructive', locked && 'opacity-60', value ? 'border-2 border-primary' : 'border border-input')}>
                <input aria-label={label} readOnly={locked} disabled={locked} inputMode="numeric" placeholder="0" value={shown} onFocus={(e) => { fresh.current = true; e.target.select(); }} onPointerUp={(e) => { if (fresh.current) { fresh.current = false; e.preventDefault(); e.currentTarget.select(); } }} aria-invalid={error || undefined} aria-describedby={tooBig || error ? `${modeId} ${capId}` : modeId}
                    onChange={(e) => onChange(e.target.value.replace(/\D/g, '').replace(/^0+/, ''))}
                    className={cn('min-w-0 flex-1 bg-transparent text-body outline-none placeholder:text-subtle-foreground', value && 'text-body-strong')} />
                <span id={modeId} className="sr-only">{mode === 'amount' ? 'in Rp' : 'in %'}</span>
            </div>
            {(tooBig || error) && <span id={capId} className="text-caption text-destructive">{tooBig ? 'Max 100%' : 'Over the limit'}</span>}
        </div>
    );
}

function Row({ label, amount, strong, signed, muted }: { label: ReactNode; amount: number; strong?: boolean; signed?: boolean; muted?: boolean }) {
    return (
        <div className="flex items-center justify-between">
            <span className={strong ? 'text-body-strong' : cn('text-body', 'text-subtle-foreground')}>{label}</span>
            <span className={cn('tabular-nums', strong ? 'text-price' : 'text-body', muted && 'text-foreground')}>{signed && amount > 0 ? '+' : signed && amount < 0 ? '−' : ''}{formatRupiah(Math.abs(amount))}</span>
        </div>
    );
}
