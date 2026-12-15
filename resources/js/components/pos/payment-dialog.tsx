import { router, usePage } from '@inertiajs/react';
import { BanknoteIcon, CheckIcon, SplitIcon } from '@/components/icons';
import { useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { Money } from '@/components/maple/money';
import type { PaidTakeaway } from '@/components/pos/pickup-dialog';
import { PosDialog } from '@/components/pos/pos-panel';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { formatRupiah, lineDiscount, parseDiscount, quote } from '@/lib/money';
import { cn, uuid } from '@/lib/utils';
import type { OpenBill, Rates } from '@/types/pos';

const HINT = 'Type 10% or an amount like 7.000. Max 100% or the price; nothing goes below Rp 0 (checked on screen and on the server).';

/** Payment of an open bill. Cashiers who can give discounts get the item-by-item table; the others get the recap. Cash is the only method switched on, so QRIS and Debit keep an empty slot. */
export function PaymentDialog({ bill, rates, onClose, onPaidTakeaway }: { bill: OpenBill; rates: Rates; onClose: () => void; onPaidTakeaway: (p: PaidTakeaway) => void }) {
    const canDiscount = usePage().props.auth.user.permissions.includes('pos.discount');
    const lines = bill.orders.flatMap((o) => o.lines).filter((l) => !l.paid);
    const canSplit = bill.type === 'dine_in' && lines.length > 1;
    const [split, setSplit] = useState(false);
    const [picked, setPicked] = useState<number[]>(lines.map((l) => l.id));
    const [lineText, setLineText] = useState<Record<number, string>>({});
    const [billText, setBillText] = useState('');
    const [receivedText, setReceivedText] = useState('');
    const [method, setMethod] = useState<'cash' | null>('cash');
    const [paying, setPaying] = useState(false);
    const [errors, setErrors] = useState<string[]>([]);
    const key = useRef<string | null>(null);
    const touch = () => (key.current = null); // any change is a new payment; a retry of the same one reuses its key

    const rows = lines.map((l) => {
        const amount = l.qty * l.unit_price;
        const text = (lineText[l.id] ?? '').trim();
        const d = text === '' || text === '0' ? null : parseDiscount(text);
        const discount = text === '' || text === '0' ? 0 : d ? lineDiscount(amount, d) : null;
        return { line: l, amount, d, discount };
    });
    const paid = rows.filter((r) => picked.includes(r.line.id));
    const billD = billText.trim() === '' || billText.trim() === '0' ? null : parseDiscount(billText);
    const q = quote(paid.map((r) => ({ amount: r.amount, discount: r.discount ?? 0 })), billD, rates);
    const billBad = (billText.trim() !== '' && billText.trim() !== '0' && !billD) || q.billDiscount === null;
    const received = Number(receivedText || 0);
    const bad = rows.some((r) => picked.includes(r.line.id) && r.discount === null) || billBad;
    const items = lines.reduce((n, l) => n + l.qty, 0);
    const toggle = (id: number) => { touch(); setPicked(picked.includes(id) ? picked.filter((x) => x !== id) : [...picked, id]); };
    const toggleSplit = (on: boolean) => { touch(); setSplit(on); if (!on) setPicked(lines.map((l) => l.id)); };

    const pay = () => {
        if (method === null) return setErrors(['Choose a payment method']);
        if (received < q.total) return setErrors(['Cash received is less than the total']);
        key.current ??= uuid();
        setPaying(true);
        setErrors([]);
        router.post(
            `/bills/${bill.id}/payments`,
            {
                idempotency_key: key.current,
                line_ids: picked,
                line_discounts: paid.filter((r) => r.d).map((r) => ({ line_id: r.line.id, ...r.d })),
                bill_discount: billD,
                received,
            },
            { preserveScroll: true, onSuccess: (page) => { onClose(); const t = page.flash.paid_takeaway as PaidTakeaway | undefined; if (t) onPaidTakeaway(t); }, onError: (e) => setErrors(Object.values(e)), onFinish: () => setPaying(false) },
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
                <p className="text-caption text-muted-foreground">Pay in parts: by item</p>
            </div>
            <Switch aria-label="Split bill" checked={split} onCheckedChange={toggleSplit} />
        </div>
    );

    return (
        <PosDialog onOpenChange={(o) => !o && onClose()} width={canDiscount ? 780 : 860} title="Payment"
            subtitle={bill.type === 'dine_in' ? `${bill.table} · ${bill.guest_name} · open bill, ${bill.orders.length} ${bill.orders.length === 1 ? 'order' : 'orders'}` : `Takeaway · ${bill.guest_name} · ${items} ${items === 1 ? 'item' : 'items'}`}>
            <div className="flex gap-6">
                {canDiscount ? (
                    <div className="flex min-w-0 flex-1 flex-col gap-2.5">
                        <div className="flex items-center gap-3 text-overline font-medium tracking-[0.06em] text-muted-foreground uppercase">
                            <span className="flex-1">Item</span><span className="w-[110px]">Discount</span><span className="w-[100px] text-right">Total</span>
                        </div>
                        {rows.map((r) => (
                            <div key={r.line.id} className="flex items-center gap-3">
                                {split && <Checkbox aria-label={r.line.name} checked={picked.includes(r.line.id)} onCheckedChange={() => toggle(r.line.id)} />}
                                <div className="min-w-0 flex-1">
                                    <p className="text-body-strong">{r.line.name}</p>
                                    <p className="text-caption text-muted-foreground">{r.line.qty} × {formatRupiah(r.line.unit_price)}</p>
                                </div>
                                <Cell aria-label={`Discount for ${r.line.name}`} value={lineText[r.line.id] ?? ''} error={r.discount === null}
                                    onChange={(v) => { touch(); setLineText({ ...lineText, [r.line.id]: v }); }} />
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
                            <Cell aria-label="Discount for the whole bill" value={billText} error={billBad} onChange={(v) => { touch(); setBillText(v); }} />
                            <span className="w-[100px] text-right text-body-strong text-success tabular-nums">−{formatRupiah(q.billDiscount ?? 0)}</span>
                        </div>
                        <hr className="border-border" />
                        <Row label="After discount" amount={q.subtotal - (q.billDiscount ?? 0)} />
                        {q.service > 0 && <Row label={`Service ${rates.service}%`} amount={q.service} />}
                        <Row label={`Tax ${rates.tax}%`} amount={q.tax} />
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
                                {split ? <Checkbox aria-label={r.line.name} checked={picked.includes(r.line.id)} onCheckedChange={() => toggle(r.line.id)} label={`${r.line.qty}x ${r.line.name}`} /> : <span className="text-subtle-foreground">{r.line.qty}x {r.line.name}</span>}
                                <Money amount={r.amount} />
                            </div>
                        ))}
                        <Row label="Subtotal" amount={q.subtotal} muted />
                        {q.service > 0 && <Row label={`Service ${rates.service}%`} amount={q.service} muted />}
                        <Row label={`Tax ${rates.tax}%`} amount={q.tax} muted />
                        {q.rounding !== 0 && <Row label="Rounding" amount={q.rounding} signed muted />}
                    </div>
                )}

                {canDiscount ? (
                    <div role="radiogroup" aria-label="Payment method" className="flex w-[220px] shrink-0 flex-col gap-2.5">
                        <span className="text-body-strong">Payment method</span>
                        <div aria-hidden className="h-[52px]" /> {/* QRIS: switched off */}
                        <button role="radio" aria-checked={cash} onClick={() => setMethod('cash')}
                            className={cn('flex h-[50px] items-center gap-2.5 rounded-md p-3.5 text-left text-body outline-none focus-visible:ring-3 focus-visible:ring-ring/30', cash ? 'border-2 border-primary bg-accent' : 'border bg-card')}>
                            <span className={cn('size-5 shrink-0 rounded-full bg-card', cash ? 'border-[6px] border-primary' : 'border-[1.5px] border-input')} /> Cash
                        </button>
                        {!cash && <div aria-hidden className="h-[50px]" />} {/* Debit: switched off; its slot holds the amount block once Cash is chosen */}
                        {cash && <>{amount}{quickButtons}{change}</>}
                        {splitRow}
                    </div>
                ) : (
                    <div className="flex min-w-0 flex-1 flex-col gap-4">
                        <span className="text-body-strong">Payment method</span>
                        <div role="radiogroup" aria-label="Payment method" className="grid grid-cols-3 gap-3">
                            <div aria-hidden /> {/* QRIS: switched off */}
                            <button role="radio" aria-checked={cash} onClick={() => setMethod('cash')} className="relative flex flex-col items-start gap-2 rounded-lg border-2 border-primary bg-accent p-4 text-left outline-none focus-visible:ring-3 focus-visible:ring-ring/30">
                                <span className="grid size-10 place-items-center rounded-full bg-success-soft text-success"><BanknoteIcon size={20} /></span>
                                <span className="text-body-strong">Cash</span>
                                <span className="text-caption text-muted-foreground">Count change</span>
                                <span className="absolute top-3 right-3 grid size-5 place-items-center rounded-full bg-primary text-primary-foreground"><CheckIcon className="size-3 stroke-[2.6]" /></span>
                            </button>
                            <div aria-hidden /> {/* Debit: switched off */}
                        </div>
                        {amount}
                        {quickButtons}
                        {change}
                        {splitRow}
                    </div>
                )}
            </div>
            {errors.length > 0 && <div role="alert" className="rounded-lg bg-destructive/10 p-3 text-body-sm text-destructive">{errors.map((e) => <p key={e}>{e}</p>)}</div>}
            <div className="flex justify-end gap-2.5">
                <Button variant="secondary" onClick={onClose}>Cancel</Button>
                <Button disabled={paying || paid.length === 0 || bad} loading={paying} onClick={pay}>
                    <CheckIcon /> {canDiscount ? `Pay ${formatRupiah(q.total)}` : 'Confirm cash payment'}
                </Button>
            </div>
        </PosDialog>
    );
}

/** Compact amount field of the discount table: a 2px maple border once something is typed. */
function Cell({ value, onChange, error, ...props }: { value: string; onChange: (v: string) => void; error?: boolean; 'aria-label': string }) {
    return (
        <input {...props} placeholder="0" value={value} aria-invalid={error || undefined} onChange={(e) => onChange(e.target.value)}
            className={cn('h-9 w-[110px] shrink-0 rounded-sm bg-card px-3 text-body outline-none placeholder:text-subtle-foreground focus-visible:ring-3 focus-visible:ring-ring/30 aria-invalid:border-destructive',
                value ? 'border-2 border-primary text-body-strong' : 'border border-input')} />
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
