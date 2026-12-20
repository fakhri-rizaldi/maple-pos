import { ArrowRightIcon, BagIcon } from '@/components/icons';
import { Button } from '@/components/ui/button';
import { useSidebar } from '@/components/ui/sidebar';
import { cn } from '@/lib/utils';
import { formatRupiah } from '@/lib/money';

/** Fixed bar under the menu on small screens: what the order holds, and the way into the Order Summary. */
export function OrderBar({ count, total, label, onOpen }: { count: number; total: number; label?: string; onOpen: () => void }) {
    const collapsed = useSidebar().state === 'collapsed';
    if (count === 0 && total === 0 && !label) return null;

    return (
        <div aria-label="Order" data-test="order-bar" className={cn('pos-touch fixed inset-x-0 bottom-0 z-40 flex items-center justify-between gap-3 border-t bg-background px-3 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]', collapsed ? 'md:left-[calc(var(--sidebar-width-icon)+18px)]' : 'md:left-[calc(var(--sidebar-width)+18px)]')}>
            <span className="flex items-center gap-2 text-body-strong"><BagIcon /> {label && `${label} · `}{count} {count === 1 ? 'item' : 'items'} · {formatRupiah(total)}</span>
            <Button size="lg" onClick={onOpen}>View order <ArrowRightIcon /></Button>
        </div>
    );
}
