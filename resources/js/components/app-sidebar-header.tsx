import { usePage } from '@inertiajs/react';
import { ChevronDownIcon } from '@/components/icons';
import { Logo } from '@/components/maple/logo';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { UserMenuContent } from '@/components/user-menu-content';
import { useInitials } from '@/hooks/use-initials';

/** Header row of the app shell: the signed-in user on the right (no search and no bell: those features do not exist). Below 768 it also carries the sidebar trigger and the logo. */
export function AppSidebarHeader() {
    const { user } = usePage().props.auth;
    const getInitials = useInitials();

    return (
        <header className="mb-5 flex h-14 shrink-0 items-center gap-4 px-4 md:px-0">
            <SidebarTrigger className="size-10 md:hidden" />
            <Logo className="size-9 md:hidden" />
            {user && (
                <DropdownMenu>
                    <DropdownMenuTrigger
                        className="ml-auto flex items-center gap-3 rounded-xl text-left outline-hidden focus-visible:ring-3 focus-visible:ring-ring/30"
                        data-test="sidebar-menu-button"
                        aria-label={`Account menu for ${user.name}`}
                    >
                        <Avatar size="md">
                            <AvatarFallback>{getInitials(user.name)}</AvatarFallback>
                        </Avatar>
                        <div className="hidden flex-col md:flex" data-test="header-user">
                            <span className="text-[13px] leading-5 font-semibold text-foreground">{user.name}</span>
                            <span className="text-caption text-muted-foreground">{user.role}</span>
                        </div>
                        <ChevronDownIcon className="hidden size-4 text-foreground md:block" />
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" className="min-w-56 rounded-lg">
                        <UserMenuContent user={user} />
                    </DropdownMenuContent>
                </DropdownMenu>
            )}
        </header>
    );
}
