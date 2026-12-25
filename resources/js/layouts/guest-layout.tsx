import { usePage } from '@inertiajs/react';
import { Logo } from '@/components/maple/logo';
import type { ReactNode } from 'react';

type Props = { outlet?: { name: string; logo_url: string | null }; table?: { name: string }; brand: { whatsapp: string | null; whatsapp_url: string | null } };

/** Phone-first shell for anonymous guests: outlet header, no staff sidebar. */
export default function GuestLayout({ children }: { children: ReactNode }) {
    const { outlet, table, brand } = usePage<Props>().props;
    return (
        <div className="guest min-h-dvh bg-background font-sans text-foreground">
            <div className="mx-auto flex min-h-dvh w-full max-w-md flex-col">
                <header className="flex items-center gap-3 px-4 py-3">
                    {outlet?.logo_url ? <img src={outlet.logo_url} alt="" className="size-10 rounded-md object-contain" /> : <Logo className="size-10 rounded-md [&_img]:object-contain" />}
                    <div className="min-w-0 flex-1">
                        <p className="truncate text-h4">{outlet?.name}</p>
                        {table && <p className="text-body-sm text-muted-foreground">Table {table.name}</p>}
                    </div>
                    {brand.whatsapp_url && (
                        <a href={brand.whatsapp_url} target="_blank" rel="noreferrer" title={brand.whatsapp ?? undefined} aria-label={`WhatsApp ${brand.whatsapp}`} className="shrink-0 text-body-sm text-link underline">
                            WhatsApp
                        </a>
                    )}
                </header>
                <main className="flex flex-1 flex-col">{children}</main>
            </div>
        </div>
    );
}
