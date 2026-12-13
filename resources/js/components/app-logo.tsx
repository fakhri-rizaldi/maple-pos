import { Logo } from '@/components/maple/logo';

/** Sidebar brand lockup: the mark, then the name and tagline; the collapsed sidebar keeps only the (smaller) mark. */
export default function AppLogo() {
    return (
        <>
            <Logo className="size-12 group-data-[collapsible=icon]:size-11" />
            <div className="flex flex-col gap-px group-data-[collapsible=icon]:hidden">
                <span className="text-brand whitespace-nowrap text-foreground">The Maple</span>
                <span className="text-overline tracking-[0.08em] whitespace-nowrap text-subtle-foreground uppercase">Board Game Cafe</span>
            </div>
        </>
    );
}
