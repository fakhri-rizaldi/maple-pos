import { Link, usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import AppLogo from '@/components/app-logo';
import { XIcon } from '@/components/icons';
import { NavMain } from '@/components/nav-main';
import {
    Sidebar,
    SidebarContent,
    SidebarHeader,
    useSidebar,
} from '@/components/ui/sidebar';
import { dashboard } from '@/routes';
import type { ServerNavItem } from '@/types';

export function AppSidebar() {
    const { nav } = usePage().props;
    const { setOpen } = useSidebar();

    // Expanded at >= 1280, icons only on tablets; below 768 the sidebar is a sheet.
    useEffect(() => {
        const wide = window.matchMedia('(min-width: 1280px)');
        const sync = () => setOpen(wide.matches);
        sync();
        wide.addEventListener('change', sync);

        return () => wide.removeEventListener('change', sync);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarInner nav={nav} />
        </Sidebar>
    );
}

/** Logo lockup, then the nav. `sheet` is the mobile sheet (also forced by the kit), which adds a close button. */
export function SidebarInner({ nav, sheet = false }: { nav: ServerNavItem[]; sheet?: boolean }) {
    const { isMobile, setOpenMobile } = useSidebar();

    return (
        <>
            <SidebarHeader className="gap-0 p-0 px-3 pt-7 pb-9 group-data-[collapsible=icon]:items-center">
                <div className="flex items-center justify-between">
                    <Link href={dashboard()} prefetch className="flex items-center gap-2.5 pl-1 group-data-[collapsible=icon]:mr-3 group-data-[collapsible=icon]:pl-0">
                        <AppLogo />
                    </Link>
                    {(sheet || isMobile) && (
                        <button type="button" aria-label="Close menu" onClick={() => setOpenMobile(false)} className="text-muted-foreground">
                            <XIcon className="size-5" />
                        </button>
                    )}
                </div>
            </SidebarHeader>

            <SidebarContent className="gap-0 px-3 pb-4">
                {/* the design's sheet keeps the 208px nav column of the expanded sidebar */}
                <div className={sheet || isMobile ? 'w-[208px]' : undefined}>
                    <NavMain items={nav} />
                </div>
            </SidebarContent>
        </>
    );
}
