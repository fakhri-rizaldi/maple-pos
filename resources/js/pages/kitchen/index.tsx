import { Head, Link, router, usePage } from '@inertiajs/react';
import { echoIsConfigured, useEcho } from '@laravel/echo-react';
import { Volume2 } from 'lucide-react';
import { toast } from 'sonner';
import { useEffect, useRef, useState } from 'react';
import { BellIcon } from '@/components/icons';
import { EmptyState } from '@/components/maple/empty-state';
import { IconButton } from '@/components/maple/icon-button';
import { KitchenTicket, ticketId, ticketWhere } from '@/components/maple/kitchen-ticket';
import type { Ticket } from '@/components/maple/kitchen-ticket';
import { Logo } from '@/components/maple/logo';
import { Toast } from '@/components/maple/toast';
import { PosDialog } from '@/components/pos/pos-panel';
import { WasteDialog } from '@/components/pos/waste-dialog';
import type { WasteForm } from '@/components/pos/waste-dialog';
import { Button } from '@/components/ui/button';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Tabs } from '@/components/ui/tabs';
import { UserMenuContent } from '@/components/user-menu-content';
import { useInitials } from '@/hooks/use-initials';
import { NotificationHost } from '@/components/notifications/popup-host';
import { chime } from '@/lib/chime';
import { claim } from '@/lib/notifications';
import { dashboard } from '@/routes';

const COLUMNS = [['pending', 'Pending', 'warning'], ['cooking', 'Cooking', 'primary'], ['ready', 'Ready', 'success']] as const;
const reload = () => router.reload({ only: ['orders'] });
const zone = 'Asia/Jakarta';

export default function Kitchen({ orders, late_minutes, now: serverNow, waste, shared }: { orders: Ticket[]; late_minutes: number; now: string; waste: WasteForm | null; shared: { id: number; name: string }[] }) {
    const { brand } = usePage().props;
    const { auth: { user }, notifications } = usePage().props;
    const receives = !!notifications?.receives.includes('new_order_to_cook');
    const getInitials = useInitials();
    const [filter, setFilter] = useState('all');
    const [tab, setTab] = useState<string>('pending');
    // The server clock leads: the page keeps its offset so counters and the clock agree with the outlet, not the tablet.
    const offset = useRef(new Date(serverNow).getTime() - Date.now());
    const [now, setNow] = useState(() => new Date(serverNow).getTime());
    const [logging, setLogging] = useState(false);
    const [replacing, setReplacing] = useState<{ id: number; name: string } | null>(null);
    const [sending, setSending] = useState(false);
    // The server flashes the new replacement; the toast offers Undo for the length of the undo window.
    const replace = () => replacing && router.post('/shared-replacements', { ingredient_id: replacing.id }, {
        preserveScroll: true, onStart: () => setSending(true), onFinish: () => { setSending(false); setReplacing(null); },
        onSuccess: (page) => {
            const r = page.flash.replacement as { id: number; name: string; minutes: number } | undefined;
            r && toast.success(`${r.name} replaced`, { duration: r.minutes * 60000, closeButton: true, action: { label: 'Undo', onClick: () => router.post(`/shared-replacements/${r.id}/undo`, {}, { preserveScroll: true }) } });
        },
    });
    const [busy, setBusy] = useState<number | null>(null);
    const [fresh, setFresh] = useState<number[]>([]);
    const [arrival, setArrival] = useState<string | null>(null);
    // Browsers keep audio silent until the first tap; the tap itself unlocks it.
    // The banner hides on click, not pointerdown: collapsing it mid-tap would move the button under the finger and lose that tap.
    const [muted, setMuted] = useState(!navigator.userActivation?.hasBeenActive);
    const seen = useRef<Set<number> | null>(null);

    // Counters tick every second; the list is also polled as a safety net for a dropped websocket (Echo events reload the same prop at once).
    useEffect(() => {
        const tick = setInterval(() => setNow(Date.now() + offset.current), 1000);
        const poll = setInterval(() => document.visibilityState === 'visible' && reload(), 10_000);
        return () => { clearInterval(tick); clearInterval(poll); };
    }, []);

    // An order id never seen before (after the first load) is new: chime, toast and highlight it for 15 s.
    // The clear-out timers are not cancelled when the list reloads, or a poll within 15 s would leave the highlight on for good.
    const arrivalTimer = useRef<ReturnType<typeof setTimeout>>(undefined);
    useEffect(() => () => clearTimeout(arrivalTimer.current), []);
    useEffect(() => {
        const ids = orders.map((o) => o.id);
        // Everyone looking at the page sees the highlight and the banner; only the sound follows the matrix ("New order to cook"), once per order
        // even if the server's copy arrives too.
        const added = seen.current ? orders.filter((o) => !seen.current!.has(o.id) && o.status === 'pending') : [];
        seen.current = new Set(ids);
        if (added.length === 0) return;
        const last = added[added.length - 1];
        added.filter((o) => claim('new_order_to_cook', `order:${o.id}`)).length > 0 && receives && chime();
        setFresh((f) => [...f, ...added.map((o) => o.id)]);
        setArrival(`New order · ${ticketId(last)} · ${ticketWhere(last)}`);
        setTimeout(() => setFresh((f) => f.filter((id) => !added.some((o) => o.id === id))), 15_000);
        clearTimeout(arrivalTimer.current);
        arrivalTimer.current = setTimeout(() => setArrival(null), 15_000);
    }, [orders]);

    const shown = orders.filter((o) => filter === 'all' || o.type === filter);
    const n = (t: string) => orders.filter((o) => o.type === t).length;
    const advance = (id: number, to: 'cooking' | 'ready') => {
        setBusy(id);
        router.post(`/orders/${id}/status`, { to }, { preserveScroll: true, only: ['orders'], onFinish: () => setBusy(null) });
    };
    const date = new Date(now);
    const clock = (
        <>
            <p className="text-h3">{date.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', timeZone: zone })}</p>
            <p className="text-caption text-muted-foreground">{`${date.toLocaleDateString('en-US', { weekday: 'long', timeZone: zone })}, ${date.toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric', timeZone: zone })}`}</p>
        </>
    );

    return (
        <>
            <Head title="Kitchen" />
            {echoIsConfigured() && <Live />}
            <NotificationHost placement="kitchen" />
            <div className={`pos-touch flex min-h-dvh flex-col gap-4 bg-background p-6 font-sans text-foreground landscape:h-dvh landscape:overflow-hidden ${muted ? 'max-xl:pb-28' : ''}`} onClick={() => muted && setMuted(false)}>
                <header className="flex shrink-0 flex-wrap items-center gap-4">
                    <Logo className="size-10" />
                    <div>
                        <h1 className="text-h3">Kitchen Display</h1>
                        <p className="text-caption text-muted-foreground">{brand.short_name} · Kitchen</p>
                    </div>
                    {/* Below 1024 the clock sits up beside the title: it does not fit on the tabs' row. */}
                    <div className="ml-auto text-right lg:hidden">{clock}</div>
                    {/* Tabs, clock and buttons wrap to the next row together, so the filter never stays behind on the logo row. */}
                    <div className="flex min-w-0 flex-auto flex-wrap items-center gap-4 max-lg:basis-full">
                        <Tabs label="Order type" value={filter} onValueChange={setFilter}
                            items={[{ value: 'all', label: `All ${orders.length}` }, { value: 'dine_in', label: `Dine in ${n('dine_in')}` }, { value: 'takeaway', label: `Takeaway ${n('takeaway')}` }]} />
                        <div className="ml-auto flex items-center gap-4 max-lg:max-w-full max-lg:min-w-0 max-lg:flex-wrap max-lg:gap-2">
                            <div className="text-right max-lg:hidden">{clock}</div>
                            {waste && <Button variant="outline" onClick={() => setLogging(true)}>Log waste</Button>}
                            {/* A long ingredient name truncates below xl, so the tabs and buttons stay on one row; the full label is in title and aria-label. */}
                            {shared.length === 1 && (
                                <Button variant="outline" onClick={() => setReplacing(shared[0])} className="min-w-0 max-xl:max-w-52" title={`Replace ${shared[0].name.toLowerCase()}`} aria-label={`Replace ${shared[0].name.toLowerCase()}`}>
                                    <span className="truncate">Replace {shared[0].name.toLowerCase()}</span>
                                </Button>
                            )}
                            {shared.length > 1 && (
                                <DropdownMenu>
                                    <DropdownMenuTrigger asChild><Button variant="outline">Replace shared</Button></DropdownMenuTrigger>
                                    <DropdownMenuContent align="end" className="min-w-48 rounded-lg">
                                        {shared.map((i) => <DropdownMenuItem key={i.id} className="cursor-pointer max-xl:min-h-10" onSelect={() => setReplacing(i)}>Replace {i.name.toLowerCase()}</DropdownMenuItem>)}
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            )}
                            <IconButton variant="outline" aria-label="Play the new-order sound" icon={<BellIcon />} onClick={() => { chime(); setMuted(false); }} />
                            {user && (
                                <DropdownMenu>
                                    <DropdownMenuTrigger className="flex items-center justify-center gap-2 rounded-full outline-hidden max-lg:min-w-10 focus-visible:ring-3 focus-visible:ring-ring/30" aria-label={`Account menu for ${user.name}`}>
                                        <Avatar size="sm"><AvatarFallback>{getInitials(user.name)}</AvatarFallback></Avatar>
                                        <span className="max-w-28 truncate text-body-strong max-lg:hidden xl:max-w-none">{user.name}</span>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="end" className="min-w-56 rounded-lg">
                                        <DropdownMenuItem asChild><Link href={dashboard()} className="cursor-pointer">Dashboard</Link></DropdownMenuItem>
                                        <DropdownMenuSeparator />
                                        <UserMenuContent user={user} />
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            )}
                        </div>
                    </div>
                </header>
                {muted && (
                    <button type="button" className="fixed bottom-6 left-1/2 z-40 flex -translate-x-1/2 items-center justify-center gap-2 rounded-xl bg-warning-soft p-3 text-body-strong text-warning shadow-e3" onClick={() => { chime(); setMuted(false); }}>
                        <Volume2 className="size-5" /> Tap to enable sound for new orders
                    </button>
                )}
                {/* Portrait tablet (below 1024): one status at a time via tabs. */}
                <Tabs label="Status" className="sticky top-0 z-30 hidden shrink-0 bg-background py-2 portrait:max-[1023px]:flex" value={tab} onValueChange={setTab}
                    items={COLUMNS.map(([status, title]) => ({ value: status, label: `${title} ${shown.filter((o) => o.status === status).length}` }))} />
                {/* Landscape tablet and desktop: three columns that scroll on their own. Portrait: one status column, two tickets per row when 340px each fit. */}
                <div className="grid min-h-0 flex-1 grid-cols-1 gap-4 landscape:grid-cols-3">
                    {COLUMNS.map(([status, title, tone]) => {
                        const list = shown.filter((o) => o.status === status);
                        return (
                            <section key={status} className={`flex min-h-0 flex-col gap-3 rounded-[20px] bg-secondary p-3 landscape:overflow-y-auto portrait:max-[1023px]:grid portrait:max-[1023px]:grid-cols-[repeat(auto-fill,minmax(min(340px,100%),1fr))] portrait:max-[1023px]:content-start ${status === tab ? '' : 'portrait:max-[1023px]:hidden'}`} aria-label={title}>
                                <h2 className="flex items-center gap-2 px-1 pt-1 text-h4 portrait:max-[1023px]:hidden">{title} <Badge tone={tone} appearance="solid" size="md" className="ml-auto">{list.length}</Badge></h2>
                                {list.length === 0 && <EmptyState title="Nothing here" description="Orders appear as they move through the kitchen." />}
                                {list.map((o) => (
                                    <KitchenTicket key={o.id} ticket={o} now={now} lateMinutes={late_minutes} highlight={fresh.includes(o.id)} busy={busy === o.id} onAdvance={(to) => advance(o.id, to)} />
                                ))}
                            </section>
                        );
                    })}
                </div>
                {replacing && (
                    <PosDialog onOpenChange={(o) => !o && setReplacing(null)} width={420} title={`Replace ${replacing.name.toLowerCase()}?`} subtitle="Takes a full batch out of stock. You can undo it for 10 minutes.">
                        <div className="flex justify-end gap-2">
                            <Button variant="outline" onClick={() => setReplacing(null)}>Cancel</Button>
                            <Button loading={sending} onClick={replace}>Replace</Button>
                        </div>
                    </PosDialog>
                )}
                {waste && logging && <WasteDialog {...waste} onClose={() => setLogging(false)} />}
                {arrival && <div className="fixed right-6 bottom-6 z-40"><Toast tone="warning">{arrival}</Toast></div>}
            </div>
        </>
    );
}

/** Private 'kitchen' channel: any order change reloads the list. */
function Live() {
    useEcho('kitchen', 'OrderUpdated', reload);

    return null;
}
