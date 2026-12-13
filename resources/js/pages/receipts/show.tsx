import { Head, Link, router, useForm } from '@inertiajs/react';
import { PrinterIcon } from '@/components/icons';
import { Undo2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Logo } from '@/components/maple/logo';
import { PinInput } from '@/components/maple/pin-input';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { formatRupiah } from '@/lib/money';

type Line = { name: string; qty: number; unit_price: number; options: string[]; discount: number; total: number };
type Receipt = {
    id: number;
    bill_number: string;
    orders: string[];
    date: string;
    cashier: string | null;
    table: string | null;
    guest_name: string;
    pickup_number: string | null;
    lines: Line[];
    subtotal: number;
    bill_discount: number;
    service: number;
    tax: number;
    rounding: number;
    total: number;
    received: number;
    change: number;
    refunded: boolean;
};
type Props = {
    outlet: { name: string; address: string; phone: string; instagram: string; logo_url: string | null };
    paper_width: 58 | 80;
    footer: string;
    receipt: Receipt;
    can_cancel: boolean;
};

const n = (v: number) => v.toLocaleString('id-ID');

function Cols({ a, b, strong }: { a: string; b: string; strong?: boolean }) {
    return (
        <div className={`flex justify-between gap-2 ${strong ? 'font-bold' : ''}`}>
            <span>{a}</span>
            <span className="text-right tabular-nums">{b}</span>
        </div>
    );
}

const Rule = () => <hr className="my-2 border-dashed border-black" />;

/** Thermal receipt (58/80 mm from settings). Opened right after payment with ?print=1, which prints it once. */
export default function ReceiptShow({ outlet, paper_width, footer, receipt: r, can_cancel }: Props) {
    const [cancelling, setCancelling] = useState(false);
    useEffect(() => {
        if (!new URLSearchParams(window.location.search).has('print')) return;
        // Drop ?print=1 from the URL and Inertia's page so Back or a reload does not print again.
        router.replace({ url: window.location.pathname, preserveScroll: true, preserveState: true });
        window.print();
    }, []);

    return (
        <>
            <Head title={`Receipt ${r.bill_number}`} />
            <style>{`@page { size: ${paper_width}mm auto; margin: 0 } @media print { .no-print { display: none !important } body { background: #fff } }`}</style>
            <div className="no-print flex flex-wrap items-center gap-3 p-4">
                <Button variant="outline" asChild>
                    <Link href="/pos">Back to POS</Link>
                </Button>
                <Button className="ml-auto" onClick={() => window.print()}>
                    <PrinterIcon /> Print
                </Button>
                {can_cancel && (
                    <Button variant="destructive" onClick={() => setCancelling(true)}>
                        <Undo2 /> Cancel and refund
                    </Button>
                )}
            </div>
            <article
                style={{ width: `${paper_width}mm` }}
                className={`mx-auto box-border bg-white px-[3mm] pt-[4mm] pb-[6mm] font-mono text-black ${paper_width === 58 ? 'text-[10px]' : 'text-[12px]'} leading-snug`}
            >
                <header className="flex flex-col items-center gap-0.5 text-center">
                    {outlet.logo_url ? <img src={outlet.logo_url} alt="" className="mb-1 h-9 w-auto grayscale" /> : <Logo className="mb-1 size-9 [&_img]:drop-shadow-none [&_img]:grayscale" />}
                    <strong className="uppercase">{outlet.name}</strong>
                    {outlet.address && <span>{outlet.address}</span>}
                    {(outlet.phone || outlet.instagram) && <span>{[outlet.phone, outlet.instagram].filter(Boolean).join(' · ')}</span>}
                </header>
                <Rule />
                <Cols a="Bill" b={r.bill_number} />
                <Cols a={r.orders.length > 1 ? 'Orders' : 'Order'} b={r.orders.join(', ')} />
                <Cols a="Date" b={r.date} />
                {r.cashier && <Cols a="Cashier" b={r.cashier} />}
                {r.table ? <Cols a="Table" b={`${r.table} · ${r.guest_name}`} /> : <Cols a="Takeaway" b={`${r.pickup_number ?? ''} · ${r.guest_name}`} />}
                <Rule />
                {r.lines.map((l, i) => (
                    <div key={i} className="mb-1">
                        <strong>{l.name}</strong>
                        {l.options.length > 0 && <div className="pl-2">{l.options.join(', ')}</div>}
                        <Cols a={`${l.qty} x ${n(l.unit_price)}`} b={n(l.qty * l.unit_price)} />
                        {l.discount > 0 && <Cols a="  Discount" b={`-${n(l.discount)}`} />}
                    </div>
                ))}
                <Rule />
                <Cols a="Subtotal" b={n(r.subtotal)} />
                {r.bill_discount > 0 && <Cols a="Discount" b={`-${n(r.bill_discount)}`} />}
                {r.service > 0 && <Cols a="Service" b={n(r.service)} />}
                <Cols a="Tax" b={n(r.tax)} />
                {r.rounding !== 0 && <Cols a="Rounding" b={`${r.rounding > 0 ? '+' : '-'}${n(Math.abs(r.rounding))}`} />}
                <Cols a="TOTAL" b={formatRupiah(r.total)} strong />
                <Cols a="Cash" b={n(r.received)} />
                <Cols a="Change" b={n(r.change)} />
                <p className="mt-2 text-center font-bold">{r.refunded ? 'REFUNDED' : 'PAID'}</p>
                <Rule />
                <footer className="text-center">
                    {footer.split(' · ').map((t) => (
                        <p key={t}>{t}</p>
                    ))}
                </footer>
            </article>
            {cancelling && <CancelDialog receipt={r} onClose={() => setCancelling(false)} />}
        </>
    );
}

/** Before the kitchen starts, a paid takeaway can be cancelled with a PIN from a user who can approve refunds: stock returns, cash goes back. */
function CancelDialog({ receipt, onClose }: { receipt: Receipt; onClose: () => void }) {
    const form = useForm({ reason: '', approver_username: '', approver_pin: '' });
    const ready = form.data.reason.trim() !== '' && form.data.approver_username.trim() !== '' && form.data.approver_pin.length === 6;

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Cancel takeaway {receipt.pickup_number}</DialogTitle>
                    <DialogDescription>Pay {formatRupiah(receipt.total)} back in cash. The order leaves the kitchen and its stock goes back.</DialogDescription>
                </DialogHeader>
                <form id="cancel-form" className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); form.post(`/payments/${receipt.id}/refund`, { preserveScroll: true, onSuccess: onClose }); }}>
                    <Input label="Reason" maxLength={200} value={form.data.reason} error={form.errors.reason} onChange={(e) => form.setData('reason', e.target.value)} />
                    <div className="grid gap-3 rounded-lg bg-secondary/60 p-3">
                        <Input label="Approver username" autoComplete="off" value={form.data.approver_username} error={form.errors.approver_username}
                            onChange={(e) => form.setData('approver_username', e.target.value)} />
                        <PinInput label="Approver PIN" value={form.data.approver_pin} error={!!form.errors.approver_pin} helper={form.errors.approver_pin}
                            onChange={(v) => form.setData('approver_pin', v)} />
                    </div>
                    {/* Service errors (payment, order, shift) arrive under keys this form does not have. */}
                    {Object.entries(form.errors).filter(([k]) => !['reason', 'approver_username', 'approver_pin'].includes(k)).map(([k, e]) => (
                        <p key={k} role="alert" className="text-body-sm text-destructive">{e}</p>
                    ))}
                </form>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>Keep order</Button>
                    <Button type="submit" form="cancel-form" variant="destructive" disabled={!ready} loading={form.processing}>Cancel and refund</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
