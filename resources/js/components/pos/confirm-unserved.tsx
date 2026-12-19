import { PosDialog } from '@/components/pos/pos-panel';
import { Button } from '@/components/ui/button';
import { lineRows } from '@/lib/bundles';
import type { OpenBill } from '@/types/pos';

const WAITING = { cooking: 'Cooking', pending: 'Pending', ready: 'Ready' } as const;

/** Items of a dine-in bill the kitchen has not served yet, by status (takeaway is paid at the counter, never asked). */
export function unserved(bill: OpenBill) {
    const by: Record<string, number> = {};
    if (bill.type === 'dine_in') bill.orders.forEach((o) => { if (o.status in WAITING) by[o.status] = (by[o.status] ?? 0) + lineRows(o.lines, () => 0).filter((r) => !r.child).reduce((n, r) => n + r.qty, 0); }); // a bundle counts once
    const n = Object.values(by).reduce((a, b) => a + b, 0);

    return { n, text: n ? `${n} items not served yet (${(Object.keys(WAITING) as (keyof typeof WAITING)[]).filter((k) => by[k]).map((k) => `${by[k]} ${WAITING[k]}`).join(', ')}). Take payment now?` : '' };
}

export function ConfirmUnserved({ bill, onCancel, onConfirm }: { bill: OpenBill; onCancel: () => void; onConfirm: () => void }) {
    return (
        <PosDialog onOpenChange={(o) => !o && onCancel()} width={480} title="Not served yet">
            <p className="text-body text-subtle-foreground">{unserved(bill).text}</p>
            <div className="flex justify-end gap-2">
                <Button variant="outline" onClick={onCancel}>Cancel</Button>
                <Button onClick={onConfirm}>Take payment</Button>
            </div>
        </PosDialog>
    );
}
