import { Link } from '@inertiajs/react';
import { CheckCircleIcon, PlusIcon, PrinterIcon, TvIcon } from '@/components/icons';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { Button } from '@/components/ui/button';
import { formatRupiah } from '@/lib/money';

export type PaidTakeaway = { payment_id: number; pickup: string; name: string; items: number; total: number; change: number; method: string };

/** Shown on /pos after a takeaway is paid: the number to call, plus Print receipt (opens the receipt page with ?print=1 in this tab). */
export function PickupDialog({ paid, onClose }: { paid: PaidTakeaway; onClose: () => void }) {
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent close={false} style={{ maxWidth: 'min(480px, calc(100% - 2rem))' }} className="pos-touch top-[60px] max-h-[calc(100dvh-76px)] translate-y-0 gap-5 overflow-y-auto rounded-[28px] p-7">
                <div className="flex flex-col items-center gap-2 text-center">
                    <span className="grid size-14 place-items-center rounded-full bg-success-soft text-success"><CheckCircleIcon size={24} /></span>
                    <DialogTitle className="text-h3">Paid · {formatRupiah(paid.total)}</DialogTitle>
                    <DialogDescription className="text-body text-muted-foreground">{paid.method} · Takeaway for {paid.name}{paid.change > 0 && ` · change ${formatRupiah(paid.change)}`}</DialogDescription>
                </div>
                <div className="flex flex-col items-center gap-1 rounded-[20px] bg-primary p-5 text-primary-foreground shadow-glow">
                    <span className="text-body-strong">Pickup number</span>
                    <span className="text-[56px] leading-[84px] font-bold tracking-[-0.02em]" aria-label={`Pickup number ${paid.pickup}`}>{paid.pickup}</span>
                    <span className="text-body">{paid.name} · {paid.items} {paid.items === 1 ? 'item' : 'items'}</span>
                </div>
                <div className="flex items-center gap-2.5 rounded-xl bg-info-soft p-3.5 text-body-sm text-info">
                    <TvIcon size={20} className="shrink-0" />
                    <p>{paid.pickup} is in the kitchen queue and shows on the Order TV display. Call it when it moves to Ready for pickup.</p>
                </div>
                <div className="flex gap-2.5">
                    <Button variant="outline" className="flex-1" onClick={onClose}><PlusIcon /> New order</Button>
                    <Button className="flex-1" asChild><Link href={`/payments/${paid.payment_id}/receipt?print=1`}><PrinterIcon /> Print receipt</Link></Button>
                </div>
            </DialogContent>
        </Dialog>
    );
}
