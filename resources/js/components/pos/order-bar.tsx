import { ArrowRightIcon, BagIcon } from '@/components/icons';
import { Button } from '@/components/ui/button';
import { formatRupiah } from '@/lib/money';

/** Fixed bar under the menu on small screens: what the order holds, and the way into the Order Summary. */
export function OrderBar({ count, total, onOpen }: { count: number; total: number; onOpen: () => void }) {
    if (count === 0 && total === 0) return null;

    return (
        <div aria-label="Order" data-test="order-bar" className="pos-touch fixed inset-x-0 bottom-0 z-40 flex items-center justify-between gap-3 border-t bg-background px-3 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] md:left-(--sidebar-width)">
            <span className="flex items-center gap-2 text-body-strong"><BagIcon /> {count} {count === 1 ? 'item' : 'items'} · {formatRupiah(total)}</span>
            <Button size="lg" onClick={onOpen}>View order <ArrowRightIcon /></Button>
        </div>
    );
}
