import { usePage } from '@inertiajs/react';
import { ChevronUpIcon } from '@/components/icons';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { DropdownMenu, DropdownMenuContent, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { useSidebar } from '@/components/ui/sidebar';
import { UserMenuContent } from '@/components/user-menu-content';
import { useInitials } from '@/hooks/use-initials';

/** Signed-in user at the bottom of the sidebar; icon-only sidebars show just the avatar. `bare` drops the chevron to leave the name room for the bell beside it. */
export function NavUser({ bare = false }: { bare?: boolean }) {
    const { user } = usePage().props.auth;
    const { isMobile, state } = useSidebar();
    const getInitials = useInitials();
    if (!user) return null;

    return (
        <DropdownMenu>
            <DropdownMenuTrigger
                className="flex w-full items-center gap-3 rounded-xl p-2 text-left outline-hidden hover:bg-sidebar-accent focus-visible:ring-3 focus-visible:ring-ring/30 group-data-[collapsible=icon]:justify-center group-data-[collapsible=icon]:p-0"
                data-test="sidebar-menu-button"
                aria-label={`Account menu for ${user.name}`}
            >
                <Avatar size="md">
                    {user.avatar && <AvatarImage src={user.avatar} alt="" />}
                    <AvatarFallback>{getInitials(user.name)}</AvatarFallback>
                </Avatar>
                <div className="flex min-w-0 flex-1 flex-col group-data-[collapsible=icon]:hidden" data-test="header-user">
                    <span className="truncate text-[13px] leading-5 font-semibold text-foreground">{user.name}</span>
                    <span className="truncate text-caption text-muted-foreground">{user.role}</span>
                </div>
                {!bare && <ChevronUpIcon className="size-4 text-foreground group-data-[collapsible=icon]:hidden" />}
            </DropdownMenuTrigger>
            <DropdownMenuContent side={isMobile || state === 'expanded' ? 'top' : 'right'} align="end" className="min-w-56 rounded-lg">
                <UserMenuContent user={user} />
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
