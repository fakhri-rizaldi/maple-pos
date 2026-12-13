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
    SidebarGroup,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarMenuSub,
    SidebarMenuSubButton,
    SidebarMenuSubItem,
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
