import { Head, router } from '@inertiajs/react';
import { echoIsConfigured, useEcho } from '@laravel/echo-react';
import { Volume2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { EmptyState } from '@/components/maple/empty-state';
import { KitchenTicket } from '@/components/maple/kitchen-ticket';
import type { Ticket } from '@/components/maple/kitchen-ticket';
import { PageHeader } from '@/components/maple/page-header';
import { Tabs } from '@/components/ui/tabs';
import { chime } from '@/lib/chime';

const COLUMNS = [['pending', 'New'], ['cooking', 'Cooking'], ['ready', 'Ready']] as const;
const reload = () => router.reload({ only: ['orders'] });

export default function Kitchen({ orders, late_minutes }: { orders: Ticket[]; late_minutes: number }) {
    const [filter, setFilter] = useState('all');
    const [now, setNow] = useState(Date.now());
    const [busy, setBusy] = useState<number | null>(null);
    const [fresh, setFresh] = useState<number[]>([]);
    // Browsers keep audio silent until the first tap; the tap itself unlocks it.
    // The banner hides on click, not pointerdown: collapsing it mid-tap would move the button under the finger and lose that tap.
    const [muted, setMuted] = useState(!navigator.userActivation?.hasBeenActive);
    const seen = useRef<Set<number> | null>(null);

    // Minute counters tick locally; without Echo the list is polled instead.
    useEffect(() => {
        const tick = setInterval(() => setNow(Date.now()), 15_000);
        const poll = echoIsConfigured() ? undefined : setInterval(() => document.visibilityState === 'visible' && reload(), 10_000);
        return () => { clearInterval(tick); clearInterval(poll); };
    }, []);

    // An order id never seen before (after the first load) is new: chime and highlight it for 15 s.
    useEffect(() => {
        const ids = orders.map((o) => o.id);
        const added = seen.current ? ids.filter((id) => !seen.current!.has(id) && orders.find((o) => o.id === id)?.status === 'pending') : [];
        seen.current = new Set(ids);
        if (added.length === 0) return;
        chime();
        setFresh((f) => [...f, ...added]);
        const t = setTimeout(() => setFresh((f) => f.filter((id) => !added.includes(id))), 15_000);
        return () => clearTimeout(t);
    }, [orders]);

    const shown = orders.filter((o) => filter === 'all' || o.type === filter);
    const n = (t: string) => orders.filter((o) => o.type === t).length;
    const advance = (id: number, to: 'cooking' | 'ready') => {
        setBusy(id);
        router.post(`/orders/${id}/status`, { to }, { preserveScroll: true, only: ['orders'], onFinish: () => setBusy(null) });
    };

    return (
        <>
            <Head title="Kitchen" />
            {echoIsConfigured() && <Live />}
            <div className="flex flex-col gap-4 p-4 md:p-6" onClick={() => muted && setMuted(false)}>
                {muted && (
                    <button type="button" className="flex items-center justify-center gap-2 rounded-xl bg-warning-soft p-3 text-body-strong text-warning" onClick={() => { chime(); setMuted(false); }}>
                        <Volume2 className="size-5" /> Tap to enable sound for new orders
                    </button>
                )}
                <PageHeader title="Kitchen display" subtitle="Start an order when you begin cooking, mark it Ready when it is plated."
                    actions={<Tabs label="Order type" value={filter} onValueChange={setFilter}
                        items={[{ value: 'all', label: `All ${orders.length}` }, { value: 'dine_in', label: `Dine in ${n('dine_in')}` }, { value: 'takeaway', label: `Takeaway ${n('takeaway')}` }]} />} />
                {/* Landscape tablet and desktop: three columns. Portrait: one scrolling column. */}
                <div className="grid grid-cols-1 items-start gap-4 landscape:grid-cols-3">
                    {COLUMNS.map(([status, title]) => {
                        const list = shown.filter((o) => o.status === status);
                        return (
                            <section key={status} className="flex flex-col gap-3 rounded-xl bg-secondary/50 p-3" aria-label={title}>
                                <h3 className="text-h4">{title} <span className="text-muted-foreground">{list.length}</span></h3>
                                {list.length === 0 && <EmptyState title="Nothing here" description="Orders appear as they move through the kitchen." />}
                                {list.map((o) => (
                                    <KitchenTicket key={o.id} ticket={o} now={now} lateMinutes={late_minutes} highlight={fresh.includes(o.id)} busy={busy === o.id} onAdvance={(to) => advance(o.id, to)} />
                                ))}
                            </section>
                        );
                    })}
                </div>
            </div>
        </>
    );
}

/** Private 'kitchen' channel: any order change reloads the list. */
function Live() {
    useEcho('kitchen', 'OrderUpdated', reload);

    return null;
}
