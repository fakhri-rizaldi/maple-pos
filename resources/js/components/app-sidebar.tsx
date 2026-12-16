import { Link, usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import AppLogo from '@/components/app-logo';
import { XIcon } from '@/components/icons';
import { NavClock } from '@/components/nav-clock';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { NotificationBell } from '@/components/notifications/bell';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarTrigger,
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

/** Logo lockup, the nav, then the signed-in user at the bottom. `sheet` is the mobile sheet (also forced by the kit), which adds a close button. */
export function SidebarInner({ nav, sheet = false }: { nav: ServerNavItem[]; sheet?: boolean }) {
    const { isMobile, setOpenMobile } = useSidebar();

    return (
        <>
            <SidebarHeader className="gap-0 p-0 px-3 pt-7 pb-9 group-data-[collapsible=icon]:items-center">
                <div className="group/brand relative flex items-center justify-between">
                    <Link href={dashboard()} prefetch className="flex items-center gap-2.5 pl-1 group-data-[collapsible=icon]:mr-3 group-data-[collapsible=icon]:pl-0">
                        <AppLogo swap={!sheet && !isMobile} />
                    </Link>
                    {/* the toggle sits on the logo row and only takes clicks while the row is hovered or focused (always on touch screens) */}
                    {!sheet && !isMobile && (
                        <SidebarTrigger className="pointer-events-none absolute top-1/2 left-1 size-12 -translate-y-1/2 opacity-0 transition-opacity group-hover/brand:pointer-events-auto group-hover/brand:opacity-100 focus-visible:pointer-events-auto focus-visible:opacity-100 group-data-[collapsible=icon]:left-0 group-data-[collapsible=icon]:size-11 [@media(hover:none)]:pointer-events-auto [@media(hover:none)]:opacity-100" />
                    )}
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

            <SidebarFooter className="border-t border-sidebar-border px-3 py-4 group-data-[collapsible=icon]:items-center">
                <NavClock />
                {/* the bell sits next to the user; icon-only, it stacks above the avatar. Phones have it in the header instead. */}
                <div className="flex items-center gap-1 group-data-[collapsible=icon]:flex-col-reverse">
                    <div className="min-w-0 flex-1 group-data-[collapsible=icon]:flex-none"><NavUser bare={!sheet && !isMobile} /></div>
                    {!sheet && !isMobile && <NotificationBell className="size-9" />}
                </div>
            </SidebarFooter>
        </>
    );
}
