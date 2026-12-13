import { Link } from '@inertiajs/react';
import {
    CartIcon,
    DatabaseIcon,
    GridIcon,
    ReceiptIcon,
    SettingsIcon,
    SoupIcon,
    TvIcon,
    UsersIcon,
    UtensilsIcon,
} from '@/components/icons';
import {
    Armchair,
    History,
    Package,
    ShieldCheck,
    Truck,
    Warehouse,
    type LucideIcon,
} from 'lucide-react';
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
import type { ServerNavItem } from '@/types';

// Lucide stays only for glyphs the design set lacks (ingredients, suppliers, tables, access, stock, history).
type NavIcon = LucideIcon | typeof GridIcon
const icons: Record<string, NavIcon> = {
    dashboard: GridIcon,
    pos: CartIcon,
    menu: UtensilsIcon,
    tv: TvIcon,
    kitchen: SoupIcon,
    data: DatabaseIcon,
    ingredients: Package,
    suppliers: Truck,
    users: UsersIcon,
    tables: Armchair,
    access: ShieldCheck,
    stock: Warehouse,
    receipt: ReceiptIcon,
    history: History,
    settings: SettingsIcon,
};

export function NavMain({ items }: { items: ServerNavItem[] }) {
    const { isCurrentUrl } = useCurrentUrl();

    return (
        <SidebarGroup className="px-2 py-0">
            <SidebarMenu>
                {items.map((item) => {
                    const Icon = icons[item.icon] ?? GridIcon;

                    if (!item.children) {
                        return (
                            <SidebarMenuItem key={item.title}>
                                <SidebarMenuButton
                                    asChild
                                    isActive={isCurrentUrl(item.href!)}
                                    tooltip={{ children: item.title }}
                                >
                                    <Link href={item.href!} prefetch>
                                        <Icon />
                                        <span>{item.title}</span>
                                    </Link>
                                </SidebarMenuButton>
                            </SidebarMenuItem>
                        );
                    }

                    return (
                        <Collapsible
                            key={item.title}
                            asChild
                            defaultOpen
                            className="group/collapsible"
                        >
                            <SidebarMenuItem>
                                <CollapsibleTrigger asChild>
                                    <SidebarMenuButton
                                        tooltip={{ children: item.title }}
                                    >
                                        <Icon />
                                        <span>{item.title}</span>
                                    </SidebarMenuButton>
                                </CollapsibleTrigger>
                                <CollapsibleContent>
                                    <SidebarMenuSub>
                                        {item.children.map((child) => (
                                            <SidebarMenuSubItem
                                                key={child.title}
                                            >
                                                <SidebarMenuSubButton
                                                    asChild
                                                    isActive={isCurrentUrl(
                                                        child.href!,
                                                    )}
                                                >
                                                    <Link
                                                        href={child.href!}
                                                        prefetch
                                                    >
                                                        <span>{child.title}</span>
                                                    </Link>
                                                </SidebarMenuSubButton>
                                            </SidebarMenuSubItem>
                                        ))}
                                    </SidebarMenuSub>
                                </CollapsibleContent>
                            </SidebarMenuItem>
                        </Collapsible>
                    );
                })}
            </SidebarMenu>
        </SidebarGroup>
    );
}
