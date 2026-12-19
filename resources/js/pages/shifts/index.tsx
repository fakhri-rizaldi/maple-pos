import { Head, router } from '@inertiajs/react';
import { EmptyState } from '@/components/maple/empty-state';
import { SummaryCard } from '@/components/maple/summary-card';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Pagination } from '@/components/ui/pagination';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { minTableWidth, Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { useInitials } from '@/hooks/use-initials';
import { formatRupiah } from '@/lib/money';

type Row = {
    id: number;
    cashier: string;
    closed_by: string | null;
    date: string;
    time: string;
    duration: string;
    opening_cash: number;
    methods: Record<string, number>;
    sales: number;
    expected_cash: number;
    counted_cash: number | null;
    difference: number | null;
    close_note: string | null;
    open: boolean;
};
type Preset = 'today' | 'yesterday' | 'week' | 'month';
type Summary = { on_shift: { name: string; since: string; duration: string } | null; shifts: number; cashiers: number; difference: number; short: number; over: number; sales: number };

const PRESETS: Record<Preset, [string, string]> = { today: ['Today', 'today'], yesterday: ['Yesterday', 'yesterday'], week: ['This week', 'this week'], month: ['This month', 'this month'] };
const COLS = [196, 110, 150, 140, 130, 130, 130, undefined];
const cell = 'px-0! first:pl-4! last:pr-4!';
/** "− Rp 10.000" / "+ Rp 5.000" (the design's typographic minus). */
const signed = (n: number) => `${n < 0 ? '−' : '+'} ${formatRupiah(Math.abs(n))}`;

export default function ShiftLogs({ shifts, filters, summary }: { shifts: { data: Row[]; current_page: number; last_page: number; total: number }; filters: { date: Preset }; summary: Summary }) {
    const initials = useInitials();
    const period = PRESETS[filters.date][1];
    const go = (patch: Record<string, string | number | undefined>) => router.get('/shifts', { ...filters, page: undefined, ...patch }, { preserveState: true, preserveScroll: true, replace: true });
    const diffTone = summary.difference < 0 ? 'destructive' : summary.difference > 0 ? 'warning' : undefined;

    return (
        <>
            <Head title="Shift Logs" />
            <div className="flex flex-1 flex-col gap-5 px-4 pb-4 md:px-0 md:pb-px">
                <div className="flex items-center gap-3">
                    <div className="flex min-w-0 flex-1 flex-col gap-1">
                        <h1 className="text-h1 text-foreground">Shift Logs</h1>
                        <p className="text-body text-muted-foreground">Start shift, close shift and cash drawer counts</p>
                    </div>
                    <Select value={filters.date} onValueChange={(date) => go({ date })}>
                        <SelectTrigger className="w-auto" aria-label="Date range">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {Object.entries(PRESETS).map(([value, [label]]) => (
                                <SelectItem key={value} value={value}>
                                    {label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    {/* Export is not built yet: its slot stays empty so the header keeps the design's layout. */}
                    <div aria-hidden className="hidden w-[116px] md:block" />
                </div>
                <div className="grid grid-cols-2 gap-4 xl:grid-cols-4">
                    <SummaryCard
                        label="On shift now"
                        value={summary.on_shift?.name ?? 'No one'}
                        caption={summary.on_shift ? `since ${summary.on_shift.since} · ${summary.on_shift.duration}` : 'no open shift'}
                    />
                    <SummaryCard label={`Shifts ${period}`} value={summary.shifts} caption={`${summary.cashiers} ${summary.cashiers === 1 ? 'cashier' : 'cashiers'}`} />
                    <SummaryCard
                        label="Cash difference"
                        value={summary.difference === 0 ? formatRupiah(0) : signed(summary.difference)}
                        caption={`${summary.short} short, ${summary.over} over`}
                        tone={diffTone}
                    />
                    <SummaryCard label={`Sales ${period}`} value={formatRupiah(summary.sales)} caption="All methods" />
                </div>

                <div className="flex flex-1 flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
                    {shifts.data.length === 0 ? (
                        <EmptyState kind="no-results" title="No shifts" description="No shift was opened in this period." />
                    ) : (
                        <div className="overflow-x-auto rounded-md border border-border max-md:hidden">
                            <Table style={minTableWidth(COLS, 100)} className="table-fixed border-separate border-spacing-0">
                                <colgroup>
                                    {COLS.map((w, n) => (
                                        <col key={n} style={w ? { width: w } : undefined} />
                                    ))}
                                </colgroup>
                                <TableHeader>
                                    <TableRow>
                                        {['Cashier', 'Date', 'Time', 'Sales', 'Expected cash', 'Counted cash', 'Difference', 'Status'].map((h) => (
                                            <TableHead key={h} className={cell}>
                                                {h}
                                            </TableHead>
                                        ))}
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {shifts.data.map((s) => (
                                        <TableRow key={s.id} className="h-16 border-t-0 [&>td]:border-b [&>td]:border-border">
                                            <TableCell className={cell}>
                                                <div className="flex items-center gap-2.5">
                                                    <Avatar>
                                                        <AvatarFallback>{initials(s.cashier)}</AvatarFallback>
                                                    </Avatar>
                                                    <span className="truncate text-body-strong">{s.cashier}</span>
                                                </div>
                                            </TableCell>
                                            <TableCell className={`${cell} whitespace-nowrap text-body-sm text-subtle-foreground`}>{s.date}</TableCell>
                                            <TableCell className={cell}>
                                                <div className="flex flex-col">
                                                    <span className="whitespace-nowrap text-body-sm">{s.time}</span>
                                                    <span className="text-caption text-muted-foreground">{s.duration}</span>
                                                </div>
                                            </TableCell>
                                            <TableCell className={`${cell} whitespace-nowrap text-body-strong`} title={Object.entries(s.methods).map(([m, n]) => `${m} ${formatRupiah(n)}`).join(' · ') || undefined}>
                                                {formatRupiah(s.sales)}
                                            </TableCell>
                                            <TableCell className={`${cell} whitespace-nowrap text-body-sm text-subtle-foreground`}>{formatRupiah(s.expected_cash)}</TableCell>
                                            <TableCell className={`${cell} whitespace-nowrap text-body-sm text-subtle-foreground`}>{s.counted_cash === null ? '—' : formatRupiah(s.counted_cash)}</TableCell>
                                            <TableCell className={cell} title={s.close_note ? `${s.close_note}${s.closed_by ? ` (${s.closed_by})` : ''}` : undefined}>
                                                {s.difference === null ? (
                                                    <span className="text-body-sm text-muted-foreground">—</span>
                                                ) : s.difference === 0 ? (
                                                    <Badge tone="success">Balanced</Badge>
                                                ) : (
                                                    <span className={`whitespace-nowrap text-body-strong ${s.difference < 0 ? 'text-destructive' : 'text-warning'}`}>{signed(s.difference)}</span>
                                                )}
                                            </TableCell>
                                            <TableCell className={cell}>
                                                <div className="flex items-center gap-2.5">
                                                    {s.open && <span className="size-2 rounded-full bg-success" aria-hidden="true" />}
                                                    <Badge tone={s.open ? 'success' : 'neutral'}>{s.open ? 'Open' : 'Closed'}</Badge>
                                                </div>
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                    {shifts.data.length > 0 && (
                        <ul aria-label="Shifts" className="flex flex-col gap-3 md:hidden">
                            {shifts.data.map((s) => (
                                <li key={s.id} className="flex flex-col gap-3 rounded-md border border-border p-3">
                                    <div className="flex items-center gap-2.5">
                                        <Avatar>
                                            <AvatarFallback>{initials(s.cashier)}</AvatarFallback>
                                        </Avatar>
                                        <div className="flex min-w-0 flex-1 flex-col">
                                            <span className="truncate text-body-strong">{s.cashier}</span>
                                            <span className="text-caption text-muted-foreground">{s.date} · {s.time}</span>
                                        </div>
                                        <Badge tone={s.open ? 'success' : 'neutral'}>{s.open ? 'Open' : 'Closed'}</Badge>
                                    </div>
                                    <dl className="grid grid-cols-2 gap-x-3 gap-y-2 text-body-sm">
                                        {([
                                            ['Opening cash', formatRupiah(s.opening_cash)],
                                            ['Sales', formatRupiah(s.sales)],
                                            ...Object.entries(s.methods).filter(([m, n]) => m.toLowerCase() === 'qris' && n > 0).map(([m, n]) => [m, formatRupiah(n)]),
                                            ['Expected cash', formatRupiah(s.expected_cash)],
                                            ['Counted cash', s.counted_cash === null ? '—' : formatRupiah(s.counted_cash)],
                                        ] as [string, string][]).map(([k, v]) => (
                                            <div key={k} className="flex flex-col">
                                                <dt className="text-caption text-muted-foreground">{k}</dt>
                                                <dd className="whitespace-nowrap text-subtle-foreground">{v}</dd>
                                            </div>
                                        ))}
                                        <div className="flex flex-col">
                                            <dt className="text-caption text-muted-foreground">Difference</dt>
                                            <dd>
                                                {s.difference === null ? (
                                                    <span className="text-muted-foreground">—</span>
                                                ) : s.difference === 0 ? (
                                                    <Badge tone="success">Balanced</Badge>
                                                ) : (
                                                    <span className={`whitespace-nowrap text-body-strong ${s.difference < 0 ? 'text-destructive' : 'text-warning'}`}>{signed(s.difference)}</span>
                                                )}
                                            </dd>
                                        </div>
                                    </dl>
                                </li>
                            ))}
                        </ul>
                    )}
                    {shifts.last_page > 1 && (
                        <div className="flex justify-end">
                            <Pagination page={shifts.current_page} pageCount={shifts.last_page} onPageChange={(page) => go({ page })} />
                        </div>
                    )}
                </div>
            </div>
        </>
    );
}
