import { Link } from '@inertiajs/react';
import {
    Armchair,
    ChefHat,
    ClipboardList,
    Database,
    History,
    LayoutGrid,
    Monitor,
    Package,
    Settings,
    ShieldCheck,
    ShoppingCart,
    Truck,
    UtensilsCrossed,
    Users,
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

const icons: Record<string, LucideIcon> = {
    dashboard: LayoutGrid,
    pos: ShoppingCart,
    menu: UtensilsCrossed,
    tv: Monitor,
    kitchen: ChefHat,
    data: Database,
    ingredients: Package,
    suppliers: Truck,
    users: Users,
    tables: Armchair,
    access: ShieldCheck,
    stock: Warehouse,
    receipt: ClipboardList,
    history: History,
    settings: Settings,
};

export function NavMain({ items }: { items: ServerNavItem[] }) {
    const { isCurrentUrl } = useCurrentUrl();

    return (
        <SidebarGroup className="px-2 py-0">
            <SidebarMenu>
                {items.map((item) => {
                    const Icon = icons[item.icon] ?? LayoutGrid;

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
