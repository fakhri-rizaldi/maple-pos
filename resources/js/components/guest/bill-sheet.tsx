import { useEffect, useState } from 'react';
import { Money } from '@/components/maple/money';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Spinner } from '@/components/ui/spinner';
import { lineRows } from '@/lib/bundles';
import type { BundleTag } from '@/lib/bundles';
import { cn } from '@/lib/utils';

type Line = BundleTag & { name: string; qty: number; unit_price: number; options: { choice: string }[]; note: string | null };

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
                    {lineRows(bill?.lines ?? [], (l) => l.qty * l.unit_price).map((r) => (
                        <div key={r.key} className={cn('flex justify-between gap-3 text-body', r.child && 'pl-5 text-subtle-foreground')}>
                            <div className="min-w-0">
                                <p>{r.qty} × {r.name}</p>
                                {!!r.line?.options.length && <p className="text-body-sm text-muted-foreground">{r.line.options.map((o) => o.choice).join(', ')}</p>}
                                {r.line?.note && <p className="text-body-sm text-muted-foreground">Note: {r.line.note}</p>}
                            </div>
                            {r.amount !== null && <Money amount={r.amount} />}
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
