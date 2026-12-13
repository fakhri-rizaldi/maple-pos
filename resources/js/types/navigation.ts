import type { InertiaLinkProps } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';

export type BreadcrumbItem = {
    title: string;
    href: NonNullable<InertiaLinkProps['href']>;
};

export type NavItem = {
    title: string;
    href: NonNullable<InertiaLinkProps['href']>;
    icon?: LucideIcon | null;
    isActive?: boolean;
};

/** Sidebar tree shared by the server: only routes that exist and the user may open. */
export type ServerNavItem = {
    title: string;
    icon: string | null;
    href?: string;
    children?: ServerNavItem[];
};
