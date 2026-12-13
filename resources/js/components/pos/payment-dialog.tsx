import { router, usePage } from '@inertiajs/react';
import { CheckIcon } from '@/components/icons';
import { useRef, useState } from 'react';
import { Money } from '@/components/maple/money';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { formatRupiah, lineDiscount, parseDiscount, quote } from '@/lib/money';
import { uuid } from '@/lib/utils';
import type { OpenBill, Rates } from '@/types/pos';

const HINT = 'Type 10% or an amount like 7.000. Max 100% or the price; nothing goes below Rp 0 (checked on screen and on the server).';

/** Cash payment of the ticked lines (split by item = pay some lines now, the rest later). Totals here are a preview; the server recomputes. */
export function PaymentDialog({ bill, rates, onClose }: { bill: OpenBill; rates: Rates; onClose: () => void }) {
    const canDiscount = usePage().props.auth.user.permissions.includes('pos.discount');
    const lines = bill.orders.flatMap((o) => o.lines).filter((l) => !l.paid);
    const [picked, setPicked] = useState<number[]>(lines.map((l) => l.id));
    const [lineText, setLineText] = useState<Record<number, string>>({});
    const [billText, setBillText] = useState('');
    const [receivedText, setReceivedText] = useState('');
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
    const received = Number(receivedText.replace(/\D/g, '') || 0);
    const bad = rows.some((r) => picked.includes(r.line.id) && r.discount === null) || billBad;
    const canPay = !paying && paid.length > 0 && !bad && receivedText !== '' && received >= q.total;

    const pay = () => {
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
            { preserveScroll: true, onSuccess: onClose, onError: (e) => setErrors(Object.values(e)), onFinish: () => setPaying(false) },
        );
    };

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="sm:max-w-[760px]">
                <DialogHeader>
                    <DialogTitle>Payment</DialogTitle>
                    <DialogDescription>{bill.type === 'dine_in' ? bill.table : 'Takeaway'} · {bill.guest_name} · {lines.length} {lines.length === 1 ? 'item' : 'items'} to pay</DialogDescription>
                </DialogHeader>
                <div className="grid gap-6 md:grid-cols-[1fr_220px]">
                    <div className="flex flex-col gap-2 text-body-sm">
                        <div className="grid grid-cols-[1fr_110px_90px] gap-2 text-caption text-muted-foreground"><span>Item</span><span>Discount</span><span className="text-right">Total</span></div>
                        {rows.map((r) => (
                            <div key={r.line.id} className="grid grid-cols-[1fr_110px_90px] items-center gap-2">
                                {/* A takeaway is paid in one go; dine-in lines can be split across payments. */}
                                <Checkbox checked={picked.includes(r.line.id)} disabled={bill.type === 'takeaway'}
                                    onCheckedChange={() => { touch(); setPicked(picked.includes(r.line.id) ? picked.filter((x) => x !== r.line.id) : [...picked, r.line.id]); }}
                                    label={<span><span className="text-body-strong">{r.line.name}</span><span className="block text-muted-foreground">{r.line.qty} × {formatRupiah(r.line.unit_price)}</span></span>} />
                                <Input aria-label={`Discount for ${r.line.name}`} placeholder="0" disabled={!canDiscount} value={lineText[r.line.id] ?? ''} error={r.discount === null}
                                    onChange={(e) => { touch(); setLineText({ ...lineText, [r.line.id]: e.target.value }); }} />
                                <span className="text-right tabular-nums">
                                    <Money amount={r.amount - (r.discount ?? 0)} />
                                    {!!r.discount && <s className="block text-caption text-muted-foreground">{formatRupiah(r.amount)}</s>}
                                </span>
                            </div>
                        ))}
                        <div className="mt-1 flex flex-col gap-1.5 border-t pt-2">
                            <Row label="Subtotal" amount={q.subtotal} />
                            <div className="grid grid-cols-[1fr_110px_90px] items-center gap-2">
                                <span>Discount (whole bill)<span className="block text-caption text-muted-foreground">On the ticked items, after item discounts</span></span>
                                <Input aria-label="Discount for the whole bill" placeholder="0" disabled={!canDiscount} value={billText} error={billBad}
                                    onChange={(e) => { touch(); setBillText(e.target.value); }} />
                                <span className="text-right text-success tabular-nums">−{formatRupiah(q.billDiscount ?? 0)}</span>
                            </div>
                            <Row label="After discount" amount={q.subtotal - (q.billDiscount ?? 0)} />
                            {q.service > 0 && <Row label={`Service ${rates.service}%`} amount={q.service} />}
                            <Row label={`Tax ${rates.tax}%`} amount={q.tax} />
                            <Row label="Rounding" amount={q.rounding} signed />
                            <Row label="Total" amount={q.total} strong />
                            <p className="text-caption text-muted-foreground">{canDiscount ? HINT : 'You cannot give discounts.'}</p>
                        </div>
                    </div>
                    <div className="flex flex-col gap-3">
                        <span className="text-label">Payment method</span>
                        <div className="flex items-center gap-2 rounded-lg border border-primary bg-primary-soft p-3 text-body-strong"><span className="size-3 rounded-full border-4 border-primary" /> Cash</div>
                        <Input label="Cash received" inputMode="numeric" value={receivedText} error={receivedText !== '' && received < q.total ? 'Less than the total' : undefined}
                            onChange={(e) => { touch(); setReceivedText(e.target.value.replace(/[^\d.]/g, '')); }} />
                        <div className="flex flex-wrap gap-2">
                            {[['Exact', q.total], ['50.000', 50000], ['100.000', 100000]].map(([label, n]) => (
                                <Button key={label} size="sm" variant="outline" onClick={() => { touch(); setReceivedText(String(n)); }}>{label}</Button>
                            ))}
                        </div>
                        <Row label="Change" amount={Math.max(0, received - q.total)} strong />
                    </div>
                </div>
                {errors.length > 0 && <div role="alert" className="rounded-lg bg-destructive/10 p-3 text-body-sm text-destructive">{errors.map((e) => <p key={e}>{e}</p>)}</div>}
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>Cancel</Button>
                    <Button disabled={!canPay} loading={paying} onClick={pay}><CheckIcon /> Pay {formatRupiah(q.total)}</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function Row({ label, amount, strong, signed }: { label: string; amount: number; strong?: boolean; signed?: boolean }) {
    return (
        <div className={strong ? 'flex justify-between text-body-strong' : 'flex justify-between'}>
            <span>{label}</span>
            <span className="tabular-nums">{signed && amount > 0 ? '+' : signed && amount < 0 ? '−' : ''}{formatRupiah(Math.abs(amount))}</span>
        </div>
    );
}
