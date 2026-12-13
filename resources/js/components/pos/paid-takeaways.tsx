import { Link } from '@inertiajs/react';
import { ReceiptIcon } from '@/components/icons';
import { EmptyState } from '@/components/maple/empty-state';
import { Money } from '@/components/maple/money';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import type { PaidTakeaway } from '@/types/pos';

/** Today's paid takeaways still in progress; the receipt reprints and, while Pending, cancels with a refund. */
export function PaidTakeaways({ takeaways, open, onOpenChange }: { takeaways: PaidTakeaway[]; open: boolean; onOpenChange: (open: boolean) => void }) {
    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent className="w-full overflow-y-auto sm:max-w-md">
                <SheetHeader>
                    <SheetTitle>Paid takeaways</SheetTitle>
                    <SheetDescription>Today, not picked up yet · open the receipt to reprint or cancel (only while Pending)</SheetDescription>
                </SheetHeader>
                <div className="flex flex-col gap-3 px-4 pb-4">
                    {takeaways.length === 0 && <EmptyState title="No paid takeaways" description="Paid takeaways show up here until they are picked up." />}
                    {takeaways.map((t) => (
                        <div key={t.payment_id} className="flex items-center gap-3 rounded-xl border bg-card p-4">
                            <div className="min-w-0 flex-1">
                                <p className="text-body-strong">{t.pickup_number} · {t.guest_name}</p>
                                <Money amount={t.total} className="text-body-sm text-muted-foreground" />
                            </div>
                            <Badge tone={t.status === 'ready' ? 'success' : 'neutral'} className="capitalize">{t.status}</Badge>
                            <Button size="sm" variant="outline" asChild>
                                <Link href={`/payments/${t.payment_id}/receipt`}><ReceiptIcon /> Receipt</Link>
                            </Button>
                        </div>
                    ))}
                </div>
            </SheetContent>
        </Sheet>
    );
}
