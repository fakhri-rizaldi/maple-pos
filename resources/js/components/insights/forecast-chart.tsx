import { Area, CartesianGrid, ComposedChart, Line, ReferenceDot, ReferenceLine, XAxis, YAxis } from 'recharts';
import { Scroller } from '@/components/insights/scroller';
import { ChartContainer, ChartTooltip } from '@/components/ui/chart';
import { dayLabel } from '@/lib/dates';
import { jt } from '@/lib/money';

export type ActualDay = { date: string; value: number; open: boolean };
export type ForecastDay = { date: string; value: number; low: number; high: number };
type Point = { date: string; label: string; actual?: number | null; forecast?: number; range?: [number, number]; today?: boolean };

const axis = (n: number) => (n >= 1e6 || n === 0 ? `${(n / 1e6).toString().replace('.', ',')}${n ? ' jt' : ''}` : `${Math.round(n / 1e3)} rb`);

/** Net sales of the last 7 days and the forecast of the next 7 with its likely range. The same numbers follow as a table for screen readers. */
export function ForecastChart({ actual, forecast, busiest }: { actual: ActualDay[]; forecast: ForecastDay[]; busiest: ForecastDay | null }) {
    const reduceMotion = typeof window !== 'undefined' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const today = actual[actual.length - 1];
    const points: Point[] = [
        // A closed day is a gap, not a day that sold nothing.
        ...actual.map((d) => ({ date: d.date, label: dayLabel(d.date), actual: d.open || d.value ? d.value : null, ...(d === today && { today: true, forecast: d.value }) })),
        ...forecast.map((d) => ({ date: d.date, label: dayLabel(d.date), forecast: d.value, range: [d.low, d.high] as [number, number] })),
    ];
    const first = forecast[0]?.date;

    return (
        <Scroller label="Net sales chart" minWidth={680} className="flex-1">
            <div aria-hidden="true" className="flex min-h-[198px] flex-1 flex-col">
                <ChartContainer config={{ actual: { label: 'Actual', color: 'var(--chart-1)' } }} className="aspect-auto h-[198px] min-h-0 w-full flex-1">
                    <ComposedChart data={points} margin={{ top: 8, right: 22, left: 0, bottom: 0 }} accessibilityLayer={false}>
                        <CartesianGrid vertical={false} stroke="var(--border)" />
                        <XAxis dataKey="date" tickLine={false} axisLine={false} tickMargin={8} height={28} interval="preserveStartEnd" padding={{ left: 4, right: 8 }} tickFormatter={dayLabel} tick={<DayTick first={first} />} />
                        <YAxis tickLine={false} axisLine={false} width={40} tickFormatter={axis} domain={['auto', 'auto']} tick={{ textAnchor: 'start', dx: -27, fontSize: 11, style: { fill: 'var(--muted-foreground)' } }} />
                        <ChartTooltip cursor={{ stroke: 'var(--border)' }} content={<Tip />} />
                        <Area dataKey="range" stroke="none" fill="var(--range)" fillOpacity={1} isAnimationActive={false} activeDot={false} />
                        <ReferenceLine x={today.date} stroke="var(--border)" strokeWidth={2} label={{ value: 'Today', position: busiest?.date === first ? 'insideTopRight' : 'insideTopLeft', fill: 'var(--link)', fontSize: 11, offset: 6 }} />
                        <Line dataKey="actual" stroke="var(--chart-1)" strokeWidth={2.5} dot={{ r: 4, fill: 'var(--chart-1)', strokeWidth: 0 }} connectNulls isAnimationActive={!reduceMotion} type="linear" />
                        <Line dataKey="forecast" stroke="var(--chart-1)" strokeWidth={2.5} strokeDasharray="6 5" dot={false} connectNulls isAnimationActive={false} type="linear" />
                        {busiest && <ReferenceDot x={busiest.date} y={busiest.value} r={5} fill="var(--card)" stroke="var(--chart-1)" strokeWidth={2} label={<Peak text={`${dayLabel(busiest.date)} · ${jt(busiest.value)}`} />} />}
                    </ComposedChart>
                </ChartContainer>
            </div>
            <table className="sr-only">
                <caption>Net sales before tax per day</caption>
                <thead>
                    <tr>
                        <th scope="col">Day</th>
                        <th scope="col">Net sales</th>
                        <th scope="col">Likely range</th>
                    </tr>
                </thead>
                <tbody>
                    {actual.map((d) => (
                        <tr key={d.date}>
                            <th scope="row">{dayLabel(d.date)}</th>
                            <td>{d.open || d.value ? `${jt(d.value)}${d === today ? ' so far today' : ''}` : 'Closed'}</td>
                            <td />
                        </tr>
                    ))}
                    {forecast.map((d) => (
                        <tr key={d.date}>
                            <th scope="row">{dayLabel(d.date)}, forecast</th>
                            <td>{jt(d.value)}</td>
                            <td>
                                {jt(d.low)} to {jt(d.high)}
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </Scroller>
    );
}

function DayTick({ x, y, payload, first }: { x?: number; y?: number; payload?: { value: string }; first?: string }) {
    return (
        <text x={x} y={(y ?? 0) + 8} textAnchor="middle" fontSize={11} style={{ fill: first && payload!.value >= first ? 'var(--link)' : 'var(--muted-foreground)' }}>
            {dayLabel(payload!.value)}
        </text>
    );
}

/** The busiest day's pill above its point. */
function Peak({ viewBox, text }: { viewBox?: { x: number; y: number; width: number }; text: string }) {
    const [x, y, w] = [viewBox!.x + viewBox!.width / 2, viewBox!.y - 26, text.length * 6 + 8];
    return (
        <g pointerEvents="none">
            <rect x={x - w / 2} y={y} width={w} height={21} rx={10.5} fill="var(--inverse)" />
            <text x={x} y={y + 14.5} textAnchor="middle" fontSize={11} fontWeight={600} fill="var(--inverse-foreground)">
                {text}
            </text>
        </g>
    );
}

function Tip({ active, payload }: { active?: boolean; payload?: { payload: Point }[] }) {
    const p = payload?.[0]?.payload;
    if (!active || !p) return null;
    return (
        <div className="pointer-events-none flex flex-col rounded-lg bg-inverse px-2.5 py-[7px] text-caption leading-[17px] whitespace-nowrap text-inverse-foreground">
            <span className="font-semibold">
                {p.label} · {p.actual === null ? 'Closed' : jt(p.actual ?? p.forecast ?? 0)}
            </span>
            <span>{p.today ? 'Sold so far today' : p.actual !== undefined ? 'Actual' : `Forecast, likely ${jt(p.range![0])} – ${jt(p.range![1])}`}</span>
        </div>
    );
}
