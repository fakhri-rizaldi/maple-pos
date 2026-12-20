import { usePage } from '@inertiajs/react';
import { outletBrand } from '@/lib/outlet';
import { Logo } from '@/components/maple/logo';

/** Sidebar brand lockup: the mark, then the name and tagline; the collapsed sidebar keeps only the (smaller) mark. */
export default function AppLogo() {
    const { brand } = usePage().props;
    const tagline = outletBrand(brand.outlet_name).tagline;

    return (
        <>
            <Logo className="size-12 group-data-[collapsible=icon]:size-11" />
            <div className="flex flex-col gap-px group-data-[collapsible=icon]:hidden">
                <span className="text-brand line-clamp-2 max-w-[150px] break-words text-foreground" title={brand.short_name}>{brand.short_name}</span>
                {tagline && <span className="text-overline max-w-[150px] truncate tracking-[0.08em] text-subtle-foreground uppercase">{tagline}</span>}
            </div>
        </>
    );
}
