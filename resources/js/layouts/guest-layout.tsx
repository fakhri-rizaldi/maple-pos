import { usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';

type Props = { outlet?: { name: string; logo_url: string | null }; table?: { name: string } };

/** Phone-first shell for anonymous guests: outlet header, no staff sidebar. */
export default function GuestLayout({ children }: { children: ReactNode }) {
    const { outlet, table } = usePage<Props>().props;
    return (
        <div className="min-h-dvh bg-background font-sans text-foreground">
            <div className="mx-auto flex min-h-dvh w-full max-w-md flex-col">
                <header className="flex items-center gap-3 px-4 py-3">
                    <img src={outlet?.logo_url ?? '/maple/logo-mark.png'} alt="" className="size-10 rounded-md object-contain" />
                    <div className="min-w-0 flex-1">
                        <p className="truncate text-h4">{outlet?.name}</p>
                        {table && <p className="text-body-sm text-muted-foreground">Table {table.name}</p>}
                    </div>
                </header>
                <main className="flex flex-1 flex-col">{children}</main>
            </div>
        </div>
    );
}
