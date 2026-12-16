import { Scroller } from '@/components/insights/scroller';
import { cn } from '@/lib/utils';

export type HeatmapData = {
    missing: { weeks_needed: number } | null;
    weeks: number;
    levels: number;
    hours: number[];
    rows: { weekday: number; open: boolean; cells: { orders: number; level: number }[] }[];
};

// Light gets darker, dark gets lighter: busier always stands out more from the card.
const SHADES = [
    'bg-secondary', 'bg-maple-100 dark:bg-maple-800/50', 'bg-maple-200 dark:bg-maple-800', 'bg-maple-300 dark:bg-maple-700',
    'bg-maple-400 dark:bg-maple-600', 'bg-maple-500', 'bg-maple-700 dark:bg-maple-400',
];
/** Which shades a grid of 3 to 7 groups uses; 5 is the design's. */
const PICK: Record<number, number[]> = { 3: [0, 2, 5], 4: [0, 1, 3, 5], 5: [0, 1, 2, 3, 5], 6: [0, 1, 2, 3, 4, 5], 7: [0, 1, 2, 3, 4, 5, 6] };
const DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
const hour = (h: number) => String(h).padStart(2, '0');

export function HeatLegend({ levels }: { levels: number }) {
    return (
        <span aria-hidden="true" className="flex items-center gap-1 text-caption text-muted-foreground">
            Quiet
            {PICK[levels].map((s) => (
                <span key={s} className={cn('h-6 w-10 rounded-xs max-sm:w-6', SHADES[s])} />
            ))}
            Busy
        </span>
    );
}

export function Heatmap({ data }: { data: HeatmapData }) {
    return (
        <Scroller label="Busy hours" minWidth={36 + data.hours.length * 21} className="flex-1">
            <table className="-m-1 w-[calc(100%+8px)] flex-1 table-fixed border-separate border-spacing-1 text-caption">
                <caption><span className="sr-only">Average orders per hour on each weekday</span></caption>
                <colgroup>
                    <col className="w-9 max-sm:w-7" />
                    {data.hours.map((h) => (
                        <col key={h} />
                    ))}
                </colgroup>
                <thead>
                    <tr>
                        <td className="p-0" />
                        {data.hours.map((h) => (
                            <th key={h} scope="col" className="h-[15px] p-0 text-center font-normal text-muted-foreground">
                                <span className="sr-only">{hour(h)}:00</span>
                                <span aria-hidden="true">{hour(h)}</span>
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {data.rows.map((r) => (
                        <tr key={r.weekday}>
                            <th scope="row" className="p-0 text-left font-normal text-subtle-foreground">
                                <span className="sr-only">{DAYS[r.weekday - 1]}</span>
                                <span aria-hidden="true">{DAYS[r.weekday - 1].slice(0, 3)}</span>
                            </th>
                            {r.open ? (
                                r.cells.map((c, i) => {
                                    const value = `${c.orders.toLocaleString('id-ID', { maximumFractionDigits: 1 })} orders`;
                                    return (
                                        <td key={data.hours[i]} title={`${DAYS[r.weekday - 1]} ${hour(data.hours[i])}:00 · ${value}`} className={cn('h-6 rounded-xs p-0', SHADES[PICK[data.levels][c.level]])}>
                                            <span className="sr-only">{value}</span>
                                        </td>
                                    );
                                })
                            ) : (
                                <td colSpan={data.hours.length} className="h-6 rounded-xs border border-dashed border-border p-0 text-center text-muted-foreground">
                                    Closed
                                </td>
                            )}
                        </tr>
                    ))}
                </tbody>
            </table>
        </Scroller>
    );
}
