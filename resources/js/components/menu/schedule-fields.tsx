import type { ReactNode } from 'react';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { cn } from '@/lib/utils';

const DAYS = [['Mo', 'Monday'], ['Tu', 'Tuesday'], ['We', 'Wednesday'], ['Th', 'Thursday'], ['Fr', 'Friday'], ['Sa', 'Saturday'], ['Su', 'Sunday']];

export type ScheduleData = { days: number[]; all_day: boolean; starts_at: string; ends_at: string; starts_on: string; ends_on: string };

/** Days, hours and first/last day shared by bundles and menu discounts; `children` sit between the hours and the dates. */
export function ScheduleFields({ data, setData, err, children }: { data: ScheduleData; setData: <K extends keyof ScheduleData>(k: K, v: ScheduleData[K]) => void; err: Record<string, string>; children?: ReactNode }) {
    return (
        <>
            <div className="flex flex-wrap items-end justify-between gap-3">
                <div role="group" aria-label="Available on" className="flex flex-col gap-1.5">
                    <span className="text-body-strong">Available on</span>
                    <div className="flex gap-1">
                        {DAYS.map(([short, long], i) => {
                            const on = data.days.includes(i + 1);
                            return (
                                <button key={short} type="button" aria-pressed={on} aria-label={long} onClick={() => setData('days', on ? data.days.filter((d) => d !== i + 1) : [...data.days, i + 1].sort())}
                                    className={cn('h-10 w-[34px] rounded-[10px] text-body-strong outline-none focus-visible:ring-3 focus-visible:ring-ring/30', on ? 'bg-primary text-primary-foreground' : 'border border-input bg-card text-subtle-foreground hover:bg-accent')}>{short}</button>
                            );
                        })}
                    </div>
                </div>
                <div className="flex w-[150px] flex-col gap-1.5">
                    <span className="text-body-strong">Hours</span>
                    <Select value={data.all_day ? 'all' : 'range'} onValueChange={(v) => setData('all_day', v === 'all')}>
                        <SelectTrigger aria-label="Hours"><SelectValue /></SelectTrigger>
                        <SelectContent><SelectItem value="all">All day</SelectItem><SelectItem value="range">From – to</SelectItem></SelectContent>
                    </Select>
                </div>
            </div>
            {err.days && <span role="alert" className="text-caption text-destructive">Choose at least one day</span>}
            {!data.all_day && (
                <div className="grid grid-cols-2 items-start gap-3">
                    <Input label="From" type="time" value={data.starts_at} onChange={(e) => setData('starts_at', e.target.value)} error={err.starts_at && 'Set both times'} />
                    <Input label="To" type="time" value={data.ends_at} onChange={(e) => setData('ends_at', e.target.value)} error={err.ends_at && 'Set both times'} helper={data.ends_at && data.ends_at <= data.starts_at ? 'Ends the next day' : undefined} />
                </div>
            )}
            {children}
            <div className="grid grid-cols-2 items-start gap-3">
                <Input label="First day (optional)" type="date" value={data.starts_on} onChange={(e) => setData('starts_on', e.target.value)} error={err.starts_on} />
                <Input label="Last day (optional)" type="date" min={data.starts_on || undefined} value={data.ends_on} onChange={(e) => setData('ends_on', e.target.value)} error={err.ends_on && 'Choose a day after the first day'} />
            </div>
        </>
    );
}
