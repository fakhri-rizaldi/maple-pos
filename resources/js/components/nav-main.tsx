import { Link } from '@inertiajs/react';
import * as React from 'react';
import {
    CartIcon,
    ChartSqIcon,
    ChevronDownIcon,
    DatabaseIcon,
    HomeIcon,
    SettingsIcon,
} from '@/components/icons';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    SidebarGroup,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarMenuSub,
    SidebarMenuSubButton,
    SidebarMenuSubItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { cn } from '@/lib/utils';
import type { ServerNavItem } from '@/types';

// Only top-level items carry an icon; sub items are text.
const icons: Record<string, typeof HomeIcon> = {
    home: HomeIcon,
    cart: CartIcon,
    reports: ChartSqIcon,
    data: DatabaseIcon,
    settings: SettingsIcon,
};

const holds = (item: ServerNavItem, isCurrent: (href: string) => boolean): boolean =>
    item.children ? item.children.some((c) => holds(c, isCurrent)) : isCurrent(item.href!);

/** Level 2 nav group header (Stock): no icon, label at the sub item indent, chevron flips when its group opens. */
export const SubGroupButton = React.forwardRef<HTMLButtonElement, { title: string; current?: boolean } & React.ComponentProps<'button'>>(
    ({ title, current, ...props }, ref) => (
        <SidebarMenuSubButton asChild className={cn('group/stock pr-3.5 font-medium', current ? 'text-link' : 'text-sidebar-foreground')}>
            <button ref={ref} type="button" className="w-full text-left" {...props}>
                <span className="flex flex-1 items-center gap-1">
                    <span className="flex-1 truncate">{title}</span>
                    <ChevronDownIcon className={cn('size-4 shrink-0 group-data-[state=open]/stock:rotate-180', !current && 'text-subtle-foreground')} />
                </span>
            </button>
        </SidebarMenuSubButton>
    ),
);
SubGroupButton.displayName = 'SubGroupButton';

export function NavMain({ items }: { items: ServerNavItem[] }) {
    const { isCurrentUrl } = useCurrentUrl();
    const isCurrent = (href: string) => isCurrentUrl(href);
    const { state, isMobile } = useSidebar();
    // Icon mode hides the sub menus, so a group icon opens them as a flyout instead.
    const iconMode = state === 'collapsed' && !isMobile;

    const flyoutItems = (children: ServerNavItem[]): React.ReactNode =>
        children.map((child) =>
            child.children ? (
                <React.Fragment key={child.title}>
                    <DropdownMenuLabel className="text-caption text-muted-foreground">{child.title}</DropdownMenuLabel>
                    {flyoutItems(child.children)}
                </React.Fragment>
            ) : (
                <DropdownMenuItem key={child.title} asChild className={cn(isCurrent(child.href!) && 'bg-accent font-medium text-link')}>
                    <Link href={child.href!} prefetch aria-current={isCurrent(child.href!) ? 'page' : undefined}>
                        {child.title}
                    </Link>
                </DropdownMenuItem>
            ),
        );

    // Level 1 sub items sit in a group; the nested Stock group (level 2) holds level 2 links.
    const subItems = (children: ServerNavItem[], level: 1 | 2) =>
        children.map((child) =>
            child.children ? (
                <Collapsible key={child.title} asChild defaultOpen={holds(child, isCurrent)}>
                    <SidebarMenuSubItem className="flex flex-col gap-0.5">
                        <CollapsibleTrigger asChild>
                            <SubGroupButton title={child.title} current={holds(child, isCurrent)} />
                        </CollapsibleTrigger>
                        <CollapsibleContent>
                            <SidebarMenuSub className="mt-0">{subItems(child.children, 2)}</SidebarMenuSub>
                        </CollapsibleContent>
                    </SidebarMenuSubItem>
                </Collapsible>
            ) : (
                <SidebarMenuSubItem key={child.title}>
                    <SidebarMenuSubButton asChild level={level} isActive={isCurrent(child.href!)}>
                        <Link href={child.href!} prefetch>
                            <span>{child.title}</span>
                        </Link>
                    </SidebarMenuSubButton>
                </SidebarMenuSubItem>
            ),
        );

    return (
        <SidebarGroup className="p-0">
            <SidebarMenu className="group-data-[collapsible=icon]:items-center">
                {items.map((item) => {
                    const Icon = icons[item.icon ?? ''] ?? HomeIcon;

                    if (!item.children) {
                        const active = isCurrent(item.href!);

                        return (
                            <SidebarMenuItem key={item.title}>
                                <SidebarMenuButton asChild isActive={active} tooltip={{ children: item.title }}>
                                    <Link href={item.href!} prefetch>
                                        <Icon filled={active && item.icon === 'home'} />
                                        <span>{item.title}</span>
                                    </Link>
                                </SidebarMenuButton>
                            </SidebarMenuItem>
                        );
                    }

                    if (iconMode) {
                        return (
                            <SidebarMenuItem key={item.title}>
                                <DropdownMenu>
                                    <DropdownMenuTrigger asChild>
                                        <SidebarMenuButton
                                            aria-label={item.title}
                                            tone={holds(item, isCurrent) ? 'current' : undefined}
                                            tooltip={{ children: item.title }}
                                        >
                                            <Icon />
                                            <span>{item.title}</span>
                                        </SidebarMenuButton>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent side="right" align="start" className="min-w-44">
                                        <DropdownMenuLabel>{item.title}</DropdownMenuLabel>
                                        {flyoutItems(item.children)}
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            </SidebarMenuItem>
                        );
                    }

                    return (
                        <Collapsible key={item.title} asChild defaultOpen={item.title === 'POS' || holds(item, isCurrent)} className="group/collapsible">
                            <SidebarMenuItem>
                                <CollapsibleTrigger asChild>
                                    <SidebarMenuButton tone={holds(item, isCurrent) ? 'current' : undefined} tooltip={{ children: item.title }}>
                                        <Icon />
                                        <span className="flex flex-1 items-center gap-1">
                                            <span className="flex-1 truncate">{item.title}</span>
                                            <ChevronDownIcon className="size-4 shrink-0 group-data-[state=open]/collapsible:rotate-180" />
                                        </span>
                                    </SidebarMenuButton>
                                </CollapsibleTrigger>
                                <CollapsibleContent>
                                    <SidebarMenuSub>{subItems(item.children, 1)}</SidebarMenuSub>
                                </CollapsibleContent>
                            </SidebarMenuItem>
                        </Collapsible>
                    );
                })}
            </SidebarMenu>
        </SidebarGroup>
    );
}
