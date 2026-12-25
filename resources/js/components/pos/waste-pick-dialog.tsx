import { useState } from 'react';
import { Money } from '@/components/maple/money';
import { IN_KITCHEN, VoidDialog } from '@/components/pos/void-dialog';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { lineRows } from '@/lib/bundles';
import { isPaid } from '@/types/pos';
import type { OpenBill, OrderCard } from '@/types/pos';

/** The rows a restaurant mistake can still be written off: the kitchen has started or served them and nobody paid; an equal split fixed the shares. A bundle is one row. */
export function wastable(bill: OpenBill) {
    if (bill.split?.mode === 'equal') return [];
    return bill.orders.filter((o) => IN_KITCHEN.includes(o.status)).flatMap((o) =>
        lineRows(o.lines, (l) => l.qty * l.unit_price - l.discount_amount).filter((r) => !r.child && !r.lines.some(isPaid)).map((r) => ({ o, r })));
}

/** Pick the item made by mistake, then give the reason: VoidDialog opens for its order, where more of that order's items can be ticked. */
export function WastePickDialog({ bill, onClose }: { bill: OpenBill; onClose: () => void }) {
    const [picked, setPicked] = useState<{ o: OrderCard; ids: number[] } | null>(null);
    if (picked) return <VoidDialog order={picked.o} lineIds={picked.ids} onClose={onClose} />;

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="pos-touch max-h-[calc(100dvh-76px)] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>Waste: restaurant mistake</DialogTitle>
                    <DialogDescription>Pick the item made by mistake.</DialogDescription>
                </DialogHeader>
                <div className="flex flex-col gap-2">
                    {wastable(bill).map(({ o, r }) => (
                        <Button key={`${o.id}-${r.key}`} variant="outline" className="h-auto min-h-11 shrink-0 justify-between gap-3 py-2 text-left whitespace-normal" onClick={() => setPicked({ o, ids: r.lines.map((l) => l.id) })}>
                            <span className="flex min-w-0 flex-col">
                                <span className="[overflow-wrap:anywhere]">{r.qty} × {r.name} <span className="text-muted-foreground">· {o.number}</span></span>
                                {/* Variants of one item differ only by options and note; a bundle shows them per item under it. */}
                                {(r.bundle ? lineRows(r.lines, () => 0).slice(1) : [r]).map(({ key, qty, name, line: l }) => (
                                    <span key={key} className="flex flex-col text-caption text-muted-foreground">
                                        {r.bundle && <span>{qty} × {name}</span>}
                                        {!!l?.options.length && <span>{l.options.join(', ')}</span>}
                                        {l?.note && <span className="[overflow-wrap:anywhere]">Note: {l.note}</span>}
                                    </span>
                                ))}
                            </span>
                            <Money amount={r.amount ?? 0} className="shrink-0 text-muted-foreground" />
                        </Button>
                    ))}
                </div>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>Cancel</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
