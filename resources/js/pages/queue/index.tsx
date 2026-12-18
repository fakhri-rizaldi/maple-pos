import { Head, router, usePage } from '@inertiajs/react';
import { echoIsConfigured, useEchoPublic } from '@laravel/echo-react';
import { useEffect, useRef, useState } from 'react';
import { BellIcon, CalendarDIcon, CheckCircleIcon, ClockIcon } from '@/components/icons';
import { Logo } from '@/components/maple/logo';
import { MapleLeaf } from '@/components/maple/maple-leaf';
import { Badge } from '@/components/ui/badge';
import { outletBrand } from '@/lib/outlet';
import { cn } from '@/lib/utils';

type Entry = { label: string; kind: 'table' | 'takeaway' };
type Props = { outlet: { name: string; logo_url: string | null }; preparing: Entry[]; ready: Entry[]; just_ready: Entry | null; now: string };
const reload = () => router.reload({ only: ['preparing', 'ready', 'just_ready'] });
const zone = 'Asia/Jakarta';

/** Public 1920×1080 TV board: pickup numbers only. Live over the public 'queue' channel, polling every 10 s without Echo. */
export default function Queue({ outlet, preparing, ready, just_ready, now: serverNow }: Props) {
    const { brand: shared } = usePage().props;
    const { tagline } = outletBrand(outlet.name);
    const brand = shared.short_name;
    // The server clock leads: the board's date and time follow the outlet, not the screen.
    const offset = useRef(new Date(serverNow).getTime() - Date.now());
    const [now, setNow] = useState(() => new Date(serverNow).getTime());

    useEffect(() => {
        // Without Echo poll every 10 s; with it a slow 60 s poll recovers an unattended TV after a silent websocket drop.
        const poll = setInterval(reload, echoIsConfigured() ? 60_000 : 10_000);
        const tick = setInterval(() => setNow(Date.now() + offset.current), 1000);

        return () => { clearInterval(poll); clearInterval(tick); };
    }, []);

    const date = new Date(now);

    return (
        <div className="relative flex min-h-dvh flex-col gap-8 bg-background p-12 font-sans text-foreground">
            <Head title="Order queue" />
            {echoIsConfigured() && <Live />}
            {/* Placed as in the design: the corner is the pivot, the angle runs counter-clockwise. */}
            <MapleLeaf gradient className="absolute top-[34px] left-[1330px] size-16 origin-top-left -rotate-[18deg]" />
            <MapleLeaf gradient className="absolute top-[30px] left-[560px] size-10 origin-top-left rotate-[20deg]" />
            <header className="flex items-center gap-6">
                <div className="flex flex-1 items-center gap-4">
                    {outlet.logo_url ? <img src={outlet.logo_url} alt="" className="size-[72px] object-contain" /> : <Logo className="size-[72px]" />}
                    <div className="flex flex-col gap-0.5">
                        <p className="text-[40px] leading-[1.5] font-bold">{brand}</p>
                        {tagline && <p className="text-[14px] font-medium tracking-[0.08em] text-subtle-foreground uppercase">{tagline}</p>}
                    </div>
                </div>
                <div className="flex flex-1 flex-col items-center gap-1">
                    <h1 className="text-[40px] leading-[1.5] font-bold">Order Status</h1>
                    <p className="text-body-lg text-muted-foreground">Watch for your order number</p>
                </div>
                <div className="flex flex-1 flex-col items-end">
                    <p className="text-display">{date.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', timeZone: zone })}</p>
                    <p className="flex items-center gap-2 text-[20px] font-medium text-subtle-foreground">
                        <CalendarDIcon size={20} />
                        {`${date.toLocaleDateString('en-US', { weekday: 'long', timeZone: zone })}, ${date.toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric', timeZone: zone })}`}
                    </p>
                </div>
            </header>
            <main className="grid flex-1 grid-cols-2 gap-8">
                <Board title="Preparing" subtitle="Your order is being prepared" tone="warning" numbers={preparing} />
                <Board title="Ready for pickup" subtitle="Please collect your order at the counter" tone="success" numbers={ready} justReady={just_ready} />
            </main>
            <footer className="flex items-center justify-center gap-3 rounded-full bg-primary-soft px-8 py-4 text-[20px] font-medium text-accent-foreground">
                <BellIcon size={24} className="text-link" /> Your number moves to Ready for pickup when it is done. Please collect your order at the counter.
            </footer>
        </div>
    );
}

const TONE = { warning: { icon: ClockIcon, tile: 'bg-warning-soft text-warning' }, success: { icon: CheckCircleIcon, tile: 'bg-success-soft text-success' } };

function Board({ title, subtitle, tone, numbers, justReady }: { title: string; subtitle: string; tone: keyof typeof TONE; numbers: Entry[]; justReady?: Entry | null }) {
    const Icon = TONE[tone].icon;

    return (
        <section className="flex flex-col gap-6 rounded-[28px] bg-card p-8 shadow-e1" aria-label={title}>
            <div className="flex items-center gap-4">
                <span className={cn('grid size-16 shrink-0 place-items-center rounded-full', TONE[tone].tile)}><Icon size={24} /></span>
                <div className="flex flex-1 flex-col gap-0.5">
                    <h2 className="text-h1">{title}</h2>
                    <p className="text-body-lg text-muted-foreground">{subtitle}</p>
                </div>
                <Badge tone={tone} size="md">{numbers.length} {numbers.length === 1 ? 'order' : 'orders'}</Badge>
            </div>
            <hr className="border-border" />
            <ul className="flex flex-wrap gap-5">
                {numbers.map((n) => {
                    const hot = n.kind === justReady?.kind && n.label === justReady.label;

                    return (
                        <li key={`${n.kind}:${n.label}`} className={cn('flex h-[120px] w-64 flex-col items-center justify-center gap-1 rounded-[20px]', hot ? 'bg-success text-primary-foreground shadow-e2' : TONE[tone].tile)}>
                            <span className="text-[44px] leading-[1.5] font-bold tracking-[-0.02em]">{n.label}</span>
                            <span className={cn('text-[16px] font-medium', hot ? 'text-primary-foreground' : 'text-subtle-foreground')}>{hot ? 'Just ready' : n.kind === 'table' ? 'Table' : 'Takeaway'}</span>
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}

function Live() {
    useEchoPublic('queue', 'OrderUpdated', reload);

    return null;
}
