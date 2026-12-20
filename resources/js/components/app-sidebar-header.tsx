import { NotificationBell } from '@/components/notifications/bell';
import { Logo } from '@/components/maple/logo';
import { SidebarTrigger, useSidebar } from '@/components/ui/sidebar';

/** Phone-only header row (below 768): the menu trigger and the logo. From 768 there is no header: the toggle is the half-circle tab on the sidebar edge and the user sits at the sidebar bottom, so pages start at the top. */
export function AppSidebarHeader() {
    const { isMobile } = useSidebar();

    return (
        <header className="mb-5 flex h-14 shrink-0 items-center gap-4 px-4 md:hidden">
            <SidebarTrigger className="size-10" />
            <Logo className="size-9" />
            {isMobile && <NotificationBell className="ml-auto text-foreground" />}
        </header>
    );
}
