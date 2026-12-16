import { cn } from '@/lib/utils';
import { Logo } from '@/components/maple/logo';

/** Sidebar brand lockup: the mark, then the name and tagline; the collapsed sidebar keeps only the (smaller) mark. */
/** `swap`: the mark gives way to the sidebar toggle while the logo row is hovered or focused (always on touch screens). */
export default function AppLogo({ swap = false }: { swap?: boolean }) {
    return (
        <>
            <Logo className={cn('size-12 group-data-[collapsible=icon]:size-11', swap && 'transition-opacity group-hover/brand:opacity-0 group-focus-within/brand:opacity-0 [@media(hover:none)]:opacity-0')} />
            <div className="flex flex-col gap-px group-data-[collapsible=icon]:hidden">
                <span className="text-brand whitespace-nowrap text-foreground">The Maple</span>
                <span className="text-overline tracking-[0.08em] whitespace-nowrap text-subtle-foreground uppercase">Board Game Cafe</span>
            </div>
        </>
    );
}
