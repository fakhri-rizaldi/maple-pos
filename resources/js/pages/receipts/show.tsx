import { Head, Link, router, useForm } from '@inertiajs/react';
import { PrinterIcon } from '@/components/icons';
import { Undo2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { ReceiptPaper, type ReceiptData, type ReceiptOptions, type ReceiptOutlet } from '@/components/maple/receipt-paper';
import { PinInput } from '@/components/maple/pin-input';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { SegmentedToggle } from '@/components/ui/segmented-toggle';
import { formatRupiah } from '@/lib/money';
import { printerPrefs, printReceipt } from '@/lib/printer';

type Receipt = ReceiptData & { id: number; is_cash: boolean };
type Props = {
    outlet: ReceiptOutlet;
    paper_width: 58 | 80;
    footer: string;
    options: ReceiptOptions;
    receipt: Receipt;
    can_cancel: boolean;
};

/** Thermal receipt (58/80 mm from settings). ?print=1 prints it once; ?print=auto (right after a payment) follows this device's printing options. */
export default function ReceiptShow(props: Props) {
    const { outlet, paper_width, footer, options, receipt: r, can_cancel } = props;
    const [printing, setPrinting] = useState(false);
    const printed = useRef(false);
    const [cancelling, setCancelling] = useState(false);
    const print = (options?: Parameters<typeof printReceipt>[1]) => {
        setPrinting(true);
        void printReceipt(props, options).finally(() => setPrinting(false));
    };
    useEffect(() => {
        const mode = new URLSearchParams(window.location.search).get('print');
        if (!mode || printed.current) return;
        printed.current = true;
        // Drop ?print=1 from the URL and Inertia's page so Back or a reload does not print again.
        router.replace({ url: window.location.pathname, preserveScroll: true, preserveState: true });
        const { autoPrint, drawer } = printerPrefs();
        print(mode === 'auto' ? { paper: autoPrint, drawer } : undefined);
    }, []);

    return (
        <>
            <Head title={`Receipt ${r.bill_number}`} />
            <style>{`@page { size: ${paper_width}mm auto; margin: 0 } @media print { .no-print { display: none !important } body { background: #fff } }`}</style>
            <div className="no-print pos-touch flex flex-wrap items-center gap-3 p-4">
                <Button variant="outline" asChild>
                    <Link href="/pos">Back to POS</Link>
                </Button>
                <Button className="ml-auto" loading={printing} onClick={() => print()}>
                    <PrinterIcon /> Print
                </Button>
                {can_cancel && (
                    <Button variant="destructive" onClick={() => setCancelling(true)}>
                        <Undo2 /> Cancel and refund
                    </Button>
                )}
            </div>
            <div className="flex justify-center">
                <ReceiptPaper outlet={outlet} paperWidth={paper_width} footer={footer} receipt={r} options={options} method={r.method} />
            </div>
            {cancelling && <CancelDialog receipt={r} onClose={() => setCancelling(false)} />}
        </>
    );
}

/** Before the kitchen starts, a paid takeaway can be cancelled with a PIN from a user who can approve refunds: stock returns, the money goes back in cash or by transfer. */
export function CancelDialog({ receipt, onClose }: { receipt: Pick<Receipt, 'id' | 'total' | 'pickup_number'> & { is_cash: boolean }; onClose: () => void }) {
    const form = useForm({ reason: '', approver_username: '', approver_pin: '', refund_method: '' });
    const choose = !receipt.is_cash; // a non-cash payment is paid back by transfer or from the drawer
    const ready = (!choose || form.data.refund_method !== '') && form.data.reason.trim() !== '' && form.data.approver_username.trim() !== '' && form.data.approver_pin.length === 6;

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Cancel takeaway {receipt.pickup_number}</DialogTitle>
                    <DialogDescription>Pay {formatRupiah(receipt.total)} back{choose ? '' : ' in cash'}. The order leaves the kitchen and its stock goes back.</DialogDescription>
                </DialogHeader>
                <form id="cancel-form" className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); form.post(`/payments/${receipt.id}/refund`, { preserveScroll: true, onSuccess: onClose }); }}>
                    <Input label="Reason" maxLength={200} value={form.data.reason} error={form.errors.reason} onChange={(e) => form.setData('reason', e.target.value)} />
                    {choose && (
                        <div className="grid gap-1.5">
                            <span className="text-body-strong text-foreground">Pay back by</span>
                            <SegmentedToggle aria-label="Pay back by" value={form.data.refund_method} onValueChange={(v) => form.setData('refund_method', v)}
                                options={[{ value: 'transfer', label: 'Transfer' }, { value: 'cash', label: 'Cash from the drawer' }]} />
                            {form.data.refund_method === 'transfer' && <p className="text-body-sm text-muted-foreground">Send the money back to the guest's account.</p>}
                            {form.errors.refund_method && <p role="alert" className="text-body-sm text-destructive">{form.errors.refund_method}</p>}
                        </div>
                    )}
                    <div className="grid gap-3 rounded-lg bg-secondary/60 p-3">
                        <Input label="Approver username" autoComplete="off" value={form.data.approver_username} error={form.errors.approver_username}
                            onChange={(e) => form.setData('approver_username', e.target.value)} />
                        <PinInput label="Approver PIN" value={form.data.approver_pin} error={!!form.errors.approver_pin} helper={form.errors.approver_pin}
                            onChange={(v) => form.setData('approver_pin', v)} />
                    </div>
                    {/* Service errors (payment, order, shift) arrive under keys this form does not have. */}
                    {Object.entries(form.errors).filter(([k]) => !['reason', 'approver_username', 'approver_pin', ...(choose ? ['refund_method'] : [])].includes(k)).map(([k, e]) => (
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
