import { usePage } from '@inertiajs/react';
import { outletBrand } from '@/lib/outlet';
import { cn } from '@/lib/utils';
import { Logo } from '@/components/maple/logo';

/** Sidebar brand lockup: the mark, then the name and tagline; the collapsed sidebar keeps only the (smaller) mark. */
/** `swap`: the mark gives way to the sidebar toggle while the logo row is hovered or focused (always on touch screens). */
export default function AppLogo({ swap = false }: { swap?: boolean }) {
    const { brand } = usePage().props;
    const tagline = outletBrand(brand.outlet_name).tagline;

    return (
        <>
            <Logo className={cn('size-12 group-data-[collapsible=icon]:size-11', swap && 'transition-opacity group-hover/brand:opacity-0 group-focus-within/brand:opacity-0 [@media(hover:none)]:opacity-0')} />
            <div className="flex flex-col gap-px group-data-[collapsible=icon]:hidden">
                <span className="text-brand line-clamp-2 max-w-[150px] break-words text-foreground" title={brand.short_name}>{brand.short_name}</span>
                {tagline && <span className="text-overline max-w-[150px] truncate tracking-[0.08em] text-subtle-foreground uppercase">{tagline}</span>}
            </div>
        </>
    );
}
