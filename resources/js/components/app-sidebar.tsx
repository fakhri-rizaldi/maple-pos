import { Link, usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import AppLogo from '@/components/app-logo';
import { ChevronLeftIcon, ChevronRightIcon, XIcon } from '@/components/icons';
import { NavClock } from '@/components/nav-clock';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { NotificationBell } from '@/components/notifications/bell';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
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

/** Logo lockup, the nav, then the signed-in user at the bottom. `sheet` is the mobile sheet (also forced by the kit), which adds a close button. */
export function SidebarInner({ nav, sheet = false }: { nav: ServerNavItem[]; sheet?: boolean }) {
    const { isMobile, setOpenMobile, state, toggleSidebar } = useSidebar();
    const collapsed = state === 'collapsed';

    return (
        <>
            <SidebarHeader className="relative gap-0 p-0 px-3 pt-7 pb-9 group-data-[collapsible=icon]:items-center">
                <div className="group/brand relative flex items-center justify-between">
                    <Link href={dashboard()} prefetch className="flex items-center gap-2.5 pl-1 group-data-[collapsible=icon]:mr-3 group-data-[collapsible=icon]:pl-0">
                        <AppLogo />
                    </Link>
                    {(sheet || isMobile) && (
                        <button type="button" aria-label="Close menu" onClick={() => setOpenMobile(false)} className="text-muted-foreground">
                            <XIcon className="size-5" />
                        </button>
                    )}
                </div>
            {/* always-visible toggle: a half-circle on the sidebar edge, level with the logo row (the header is not clipped, so it can stick out); fidelity hides it */}
            {!sheet && !isMobile && (
                <button
                    type="button"
                    data-sidebar="trigger"
                    data-fidelity-hide
                    aria-label={collapsed ? 'Expand sidebar' : 'Collapse sidebar'}
                    onClick={toggleSidebar}
                    className="absolute top-7 -right-3 z-20 flex h-12 w-6 items-center justify-center rounded-r-full border border-l-0 border-sidebar-border bg-sidebar text-muted-foreground shadow-e1 outline-hidden before:absolute before:-inset-x-2 before:inset-y-0 hover:text-foreground focus-visible:ring-3 focus-visible:ring-sidebar-ring motion-safe:transition-colors"
                >
                    {collapsed ? <ChevronRightIcon className="size-4" /> : <ChevronLeftIcon className="size-4" />}
                </button>
            )}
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
