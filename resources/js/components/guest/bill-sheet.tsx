import { useEffect, useState } from 'react';
import { Money } from '@/components/maple/money';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Spinner } from '@/components/ui/spinner';

type Line = { name: string; qty: number; unit_price: number; options: { choice: string }[]; note: string | null };

/** Read-only running bill of the guest's table (fetched fresh each time it opens). */
export function BillSheet({ token, open, onOpenChange }: { token: string; open: boolean; onOpenChange: (open: boolean) => void }) {
    const [bill, setBill] = useState<{ lines: Line[]; total: number } | null>(null);
    const [failed, setFailed] = useState<string | null>(null);

    useEffect(() => {
        if (!open) return;
        setBill(null);
        setFailed(null);
        fetch(`/t/${token}/bill`, { headers: { Accept: 'application/json' } })
            .then((r) => (r.ok ? r.json() : Promise.reject(r)))
            .then(setBill)
            .catch((r) => setFailed(r?.status === 404 ? "This table's QR code changed. Please ask the staff." : 'Could not load the bill. Try again.'));
    }, [open, token]);

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent side="bottom" className="mx-auto max-h-[85dvh] max-w-md overflow-y-auto rounded-t-2xl">
                <SheetHeader>
                    <SheetTitle>My table's bill</SheetTitle>
                    <SheetDescription>Everything ordered at this table so far, before tax. Pay at the cashier.</SheetDescription>
                </SheetHeader>
                <div className="flex flex-col gap-3 px-4 pb-6">
                    {failed && <p role="alert" className="text-body text-destructive">{failed}</p>}
                    {!bill && !failed && <Spinner />}
                    {bill?.lines.length === 0 && <p className="text-body text-muted-foreground">Nothing ordered yet.</p>}
                    {bill?.lines.map((l, i) => (
                        <div key={i} className="flex justify-between gap-3 text-body">
                            <div className="min-w-0">
                                <p>{l.qty} × {l.name}</p>
                                {l.options.length > 0 && <p className="text-body-sm text-muted-foreground">{l.options.map((o) => o.choice).join(', ')}</p>}
                                {l.note && <p className="text-body-sm text-muted-foreground">Note: {l.note}</p>}
                            </div>
                            <Money amount={l.qty * l.unit_price} />
                        </div>
                    ))}
                    {bill && bill.lines.length > 0 && (
                        <div className="flex justify-between border-t pt-3 text-body-strong">
                            <span>Subtotal</span>
                            <Money amount={bill.total} />
                        </div>
                    )}
                </div>
            </SheetContent>
        </Sheet>
    );
}
