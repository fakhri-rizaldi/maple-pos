import { useForm } from '@inertiajs/react';
import { toast } from 'sonner';
import { CheckIcon, PlusIcon, TrashIcon } from '@/components/icons';
import { IconButton } from '@/components/maple/icon-button';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';

type Value = string | number | boolean | Band[];
type Band = [number, number | string, number | string]; // from week, to week, weight
type Values = Record<string, Record<string, Value>>;
export type InsightsSettings = { values: Values; fields: Record<string, { default: Value; min: number | null; max: number | null }>; gemini_key: boolean };

const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
/** The fields that take a fraction. */
const DECIMAL = ['forecast.trend_min', 'forecast.trend_max', 'cards.attach_rate_min', 'cards.attach_uplift'];
/** Group title, what it is about, and its fields: [key, label, one line of explanation]. */
const GROUPS: [string, string, [string, string, string][]][] = [
    ['Schedule', 'When Maple makes new insights by itself.', [
        ['schedule.weekly_day', 'Day', 'The day of the weekly run'],
        ['schedule.weekly_time', 'Time', 'Best before opening, Jakarta time'],
    ]],
    ['Forecast', 'How past sales become the forecast. Recent weeks count more than old ones.', [
        ['forecast.history_weeks', 'Weeks of history', 'How far back the forecast looks'],
        ['forecast.min_history_weeks', 'Weeks before the first forecast', 'With less history there is no forecast yet'],
        ['forecast.horizon_days', 'Days ahead', 'How many days each run forecasts; 14 keeps the page filled all week'],
        ['forecast.trend_window_weeks', 'Trend window (weeks)', 'These last weeks are compared with as many before them'],
        ['forecast.trend_min', 'Lowest trend', '0.8 = a falling trend lowers the forecast by 20% at most'],
        ['forecast.trend_max', 'Highest trend', '1.2 = a rising trend lifts the forecast by 20% at most'],
        ['forecast.accuracy_weeks', 'Weeks for accuracy', 'Past forecasts compared with what was really sold'],
        ['forecast.range_low_pct', 'Likely range from (percentile)', '10 = one day in ten may end lower'],
        ['forecast.range_high_pct', 'Likely range to (percentile)', '90 = one day in ten may end higher'],
        ['forecast.range_min_samples', 'Days needed for a range', 'With fewer, all weekdays are used together'],
        ['prep.min_days_new_menu', 'Days before a new item counts', 'A menu item younger than this is left out'],
        ['forecast.weight_bands', 'Weight of each week', 'A higher weight counts more. Week 1 is the most recent; the weeks must cover the whole history.'],
    ]],
    ['Busy hours', 'The grid of orders per hour.', [
        ['heatmap.weeks', 'Weeks to average', 'How many past weeks the grid uses'],
        ['heatmap.levels', 'Colour steps', 'How many shades there are from quiet to busy'],
    ]],
    ['Staffing', 'How many people a shift needs.', [
        ['staff.cashier_capacity_per_hour', 'Orders per cashier per hour', 'What one cashier can handle'],
        ['staff.kitchen_capacity_per_hour', 'Portions per cook per hour', 'What one person in the kitchen can make'],
        ['staff.min_cashier', 'Fewest cashiers', 'Never suggest fewer while open'],
        ['staff.min_kitchen', 'Fewest in the kitchen', 'Never suggest fewer while open'],
        ['staff.min_surplus_to_flag', 'Too many people from', 'Say so when this many more than needed are scheduled'],
        ['staff.max_rows', 'Shifts in the list', 'The nearest shifts that do not match, plus the busiest day'],
    ]],
    ['Stock warnings', 'Days until an ingredient runs out. Goods Receipt colours its restock list with these too.', [
        ['stock.danger_days', 'Red at (days left)', 'Also makes a Warning card'],
        ['stock.warning_days', 'Yellow at (days left)', 'Must be more than red'],
    ]],
    ['Cards', "What is worth a card in This week's summary.", [
        ['cards.max', 'Cards at most', 'The most valuable ones are shown'],
        ['cards.attach_rate_min', 'Ordered together from', '0.5 = half of the orders with item A also have item B'],
        ['cards.attach_min_orders', 'Orders needed', 'With fewer orders of item A there is no Opportunity card'],
        ['cards.attach_window_days', 'Days to look at', 'The period for items ordered together'],
        ['cards.attach_uplift', 'Expected extra sales', '0.2 = one in five of the other guests would add it; used to rank cards'],
        ['cards.margin_drop_pct', 'Margin fell by (%)', 'A bigger drop makes a Risk card'],
        ['cards.margin_compare_days', 'Compared with (days ago)', 'The margin back then'],
        ['cards.deviation_pct', 'Sales off the forecast by (%)', 'A bigger gap over the last 7 days makes an Info card'],
    ]],
    ['Confidence', 'When a card says high or medium. Everything else says low.', [
        ['confidence.high_min_weeks', 'High from (weeks of history)', 'Less history is never high'],
        ['confidence.high_max_error_pct', 'High up to (% off)', 'Average difference between forecast and actual'],
        ['confidence.medium_max_error_pct', 'Medium up to (% off)', 'Must be more than high'],
    ]],
    ['Gemini', 'Gemini only writes the card texts. It never gets amounts, guest names or phone numbers.', [
        ['gemini.enabled', 'Let Gemini write the texts', 'Off: Maple uses its own template texts'],
        ['gemini.timeout_seconds', 'Wait for an answer (seconds)', 'All tries together stop after 60 seconds'],
        ['gemini.max_retries', 'Extra tries', 'When Gemini is busy or does not answer'],
        ['gemini.max_input_tokens', 'Longest request (tokens)', 'Cards that do not fit keep the template text'],
    ]],
];

/** Settings › Insights: the parameters of the calculations. One Save sends them all; the server checks every limit. */
export function InsightsSection({ data }: { data: InsightsSettings }) {
    const form = useForm<Values>(
        Object.fromEntries(Object.entries(data.values).map(([g, v]) => [g, Object.fromEntries(Object.entries(v).map(([n, x]) => [n, x === 0 && data.fields[`${g}.${n}`].default === 0 ? '' : x]))])),
    );
    const errors = form.errors as Record<string, string | undefined>;
    const put = (key: string, value: Value) => {
        const [group, name] = key.split('.');
        form.setData((d) => ({ ...d, [group]: { ...d[group], [name]: value } }));
    };
    const reset = () => {
        Object.entries(data.fields).forEach(([key, f]) => put(key, f.default));
        form.clearErrors();
        toast.info('Defaults filled in. Save changes to use them.');
    };

    const control = ([key, label, helper]: [string, string, string]) => {
        const [group, name] = key.split('.');
        const value = form.data[group][name];
        const { min, max } = data.fields[key];
        if (Array.isArray(value)) return <Bands key={key} label={label} helper={helper} bands={value} error={errors[key]} onChange={(b) => put(key, b)} />;
        if (typeof value === 'boolean') return <div key={key} className="sm:col-span-2 lg:col-span-3"><Switch label={label} description={errors[key] ?? helper} checked={value} onCheckedChange={(v) => put(key, v)} /></div>;
        if (key === 'schedule.weekly_day')
            return (
                <Field key={key} id={key} label={label} helper={helper} error={errors[key]}>
                    <Select value={String(value)} onValueChange={(v) => put(key, v)}>
                        <SelectTrigger id={key}>
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {DAYS.map((d) => (
                                <SelectItem key={d} value={d} className="capitalize">
                                    {d[0].toUpperCase() + d.slice(1)}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </Field>
            );
        if (min === null && max === null) return <Input key={key} type="time" label={label} helper={helper} error={errors[key]} value={String(value)} onChange={(e) => put(key, e.target.value)} />;
        return (
            <Input
                key={key}
                type="number"
                inputMode="decimal"
                step={DECIMAL.includes(key) ? 0.1 : 1}
                label={label}
                helper={`${helper} (${min === null ? `up to ${max}` : `${min}\u2060–\u2060${max}`})`}
                error={errors[key]}
                placeholder={String(data.fields[key].default)}
                value={String(value)}
                onChange={(e) => put(key, e.target.value)}
            />
        );
    };

    return (
        <form
            noValidate // the limits are checked by the server, which words them per field
            onSubmit={(e) => {
                e.preventDefault();
                // An empty number field means its default; the server still checks every limit.
                form.transform((d) => Object.fromEntries(Object.entries(d).map(([g, v]) => [g, Object.fromEntries(Object.entries(v).map(([n, x]) => [n, x === '' && typeof data.fields[`${g}.${n}`].default === 'number' ? data.fields[`${g}.${n}`].default : x]))])));
                form.put('/settings/insights', { preserveScroll: true, onError: () => toast.error('Not saved: check the fields in red') });
            }}
            className="flex min-w-0 flex-1 flex-col gap-5 rounded-xl bg-card p-6 shadow-e1"
        >
            <div className="flex flex-wrap items-center gap-3">
                <div className="flex min-w-0 flex-1 basis-60 flex-col gap-0.5">
                    <h2 className="text-h3">Insights</h2>
                    <p className="max-w-[31rem] text-caption text-muted-foreground">The numbers behind Insights & Forecast. Changes count from the next run, or at once with Refresh on that page.</p>
                </div>
                <Button type="button" variant="outline" onClick={reset}>
                    Reset to defaults
                </Button>
                <Button type="submit" disabled={form.processing}>
                    <CheckIcon /> Save changes
                </Button>
            </div>

            {GROUPS.map(([title, about, fields]) => (
                <fieldset key={title} className="flex min-w-0 flex-col gap-3 border-t border-border pt-4">
                    <legend className="float-left text-body-strong">{title}</legend>
                    <div className="flex flex-wrap items-center gap-2">
                        <p className="text-caption text-muted-foreground">{about}</p>
                        {title === 'Gemini' && <Badge tone={data.gemini_key ? 'success' : 'neutral'}>{data.gemini_key ? 'Connected' : 'No key: template texts are used'}</Badge>}
                    </div>
                    <div className="grid grid-cols-[minmax(0,1fr)] items-start gap-x-3 gap-y-4 sm:grid-cols-2 lg:grid-cols-3">{fields.map(control)}</div>
                </fieldset>
            ))}
        </form>
    );
}

/** "Weeks 1 to 4 count 3 times": each row starts where the one above ends, so there can be no gap. */
function Bands({ label, helper, bands, error, onChange }: { label: string; helper: string; bands: Band[]; error?: string; onChange: (b: Band[]) => void }) {
    const change = (next: Band[]) => {
        let from = 1;
        onChange(next.map(([, to, weight]) => {
            const row: Band = [from, to, weight];
            from = Number(to) + 1;
            return row;
        }));
    };
    const last = bands[bands.length - 1];

    return (
        <div role="group" aria-label={label} className="flex flex-col gap-2 sm:col-span-2 lg:col-span-3">
            <span className="text-body-strong">{label}</span>
            {bands.map((b, i) => (
                <div key={i} className="flex items-center gap-1.5 text-body text-subtle-foreground">
                    <span className="w-[72px] shrink-0">Week {b[0]} to</span>
                    <div className="w-16">
                        <Input type="number" aria-label={`Row ${i + 1}: last week`} aria-invalid={error ? true : undefined} value={String(b[1])} onChange={(e) => change(bands.map((x, n) => (n === i ? [x[0], e.target.value, x[2]] : x)))} />
                    </div>
                    <span>weight</span>
                    <div className="w-16">
                        <Input type="number" step="any" aria-label={`Row ${i + 1}: weight`} aria-invalid={error ? true : undefined} value={String(b[2])} onChange={(e) => change(bands.map((x, n) => (n === i ? [x[0], x[1], e.target.value] : x)))} />
                    </div>
                    {bands.length > 1 && (
                        <IconButton variant="ghost" icon={<TrashIcon />} aria-label={`Remove row ${i + 1}`} onClick={() => change(bands.filter((_, n) => n !== i))} />
                    )}
                </div>
            ))}
            <Button type="button" variant="outline" size="sm" className="self-start" onClick={() => change([...bands, [0, Number(last[1]) + 4, 1]])}>
                <PlusIcon /> Add weeks
            </Button>
            <span role={error ? 'alert' : undefined} className={error ? 'text-caption text-destructive' : 'text-caption text-muted-foreground'}>{error ?? helper}</span>
        </div>
    );
}
