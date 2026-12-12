import { Head, router } from '@inertiajs/react';
import { echoIsConfigured, useEchoPublic } from '@laravel/echo-react';
import { useEffect } from 'react';
import { cn } from '@/lib/utils';

type Props = { outlet: { name: string; logo_url: string | null }; preparing: string[]; ready: string[] };
const reload = () => router.reload({ only: ['preparing', 'ready'] });

/** Public 1920×1080 TV board: pickup numbers only. Live over the public 'queue' channel, polling every 10 s without Echo. */
export default function Queue({ outlet, preparing, ready }: Props) {
    useEffect(() => {
        // Without Echo poll every 10 s; with it a slow 60 s poll recovers an unattended TV after a silent websocket drop.
        const id = setInterval(reload, echoIsConfigured() ? 60_000 : 10_000);
        return () => clearInterval(id);
    }, []);

    return (
        <div className="flex min-h-dvh flex-col bg-background p-10 font-sans text-foreground">
            <Head title="Order queue" />
            {echoIsConfigured() && <Live />}
            <header className="flex items-center gap-5">
                <img src={outlet.logo_url ?? '/maple/logo-mark.png'} alt="" className="size-20 rounded-lg object-contain" />
                <h1 className="text-h1">{outlet.name}</h1>
            </header>
            <main className="mt-8 grid flex-1 grid-cols-2 gap-8">
                <Column title="Preparing" numbers={preparing} tone="bg-card" />
                <Column title="Ready for pickup" numbers={ready} tone="bg-success-soft text-success" />
            </main>
        </div>
    );
}

function Column({ title, numbers, tone }: { title: string; numbers: string[]; tone: string }) {
    return (
        <section className="flex flex-col gap-6 rounded-3xl bg-secondary/50 p-8" aria-label={title}>
            <h2 className="text-h2">{title}</h2>
            <ul className="grid grid-cols-2 gap-4">
                {numbers.map((n) => <li key={n} className={cn('rounded-2xl py-6 text-center text-[64px] font-bold leading-none shadow-e1', tone)}>{n}</li>)}
            </ul>
        </section>
    );
}

function Live() {
    useEchoPublic('queue', 'OrderUpdated', reload);

    return null;
}
