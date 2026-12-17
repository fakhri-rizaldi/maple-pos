import { Link } from '@inertiajs/react';
import { ArrowRightIcon } from '@/components/icons';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { dayMonth } from '@/lib/dates';
import { daysLeft, stockText, suggestionLine, type Suggestion } from '@/lib/restock';

const runsOut = (today: string, days: number) => dayMonth(new Date(Date.parse(today) + Math.floor(days) * 86_400_000).toISOString().slice(0, 10));

/** Ingredients that run out first, at the pace of the last 14 days. */
export function RunningOut({ rows, today, canReceive }: { rows: Suggestion[]; today: string; canReceive: boolean }) {
    return (
        <section aria-label="Ingredients running out" className="flex min-w-0 flex-col gap-4 rounded-xl bg-card p-5 shadow-e1">
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                <div className="flex min-w-0 flex-1 basis-60 flex-col gap-0.5">
                    <h2 className="text-h4 text-foreground">Ingredients running out</h2>
                    <p className="text-caption text-muted-foreground">Stock now ÷ average use per day over the last 14 days</p>
                </div>
                {canReceive && (
                    <Button asChild variant="link" size="sm">
                        <Link href="/goods-receipts">
                            Open Goods Receipt <ArrowRightIcon aria-hidden="true" />
                        </Link>
                    </Button>
                )}
            </div>
            {rows.length === 0 ? (
                <p className="text-body text-muted-foreground">Nothing to predict yet: no ingredient was used in the last 14 days.</p>
            ) : (
                <table className="w-full text-body">
                    <thead className="text-left text-overline text-muted-foreground">
                        <tr className="border-b border-border">
                            <th scope="col" className="pb-2 font-medium">Ingredient</th>
                            <th scope="col" className="pb-2 font-medium max-sm:hidden">Stock now</th>
                            <th scope="col" className="pb-2 font-medium max-sm:hidden">Used per day</th>
                            <th scope="col" className="pb-2 font-medium">Runs out</th>
                            <th scope="col" className="pb-2 font-medium max-md:hidden">Suggested to buy</th>
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((r) => (
                            <tr key={r.id} className="border-b border-border last:border-b-0">
                                <td className="py-2.5 pr-3">
                                    <span className="text-body-strong text-foreground">{r.name}</span>
                                    <span className="block text-caption text-muted-foreground md:hidden">{r.buy_units > 0 && 'Buy '}{suggestionLine(r)}</span>
                                </td>
                                <td className="py-2.5 pr-3 max-sm:hidden">{stockText(r.stock!, r.base_unit)}</td>
                                <td className="py-2.5 pr-3 text-subtle-foreground max-sm:hidden">{stockText(Math.round(r.daily_usage! * 10) / 10, r.base_unit)}</td>
                                <td className="py-2.5 pr-3">
                                    <span className="flex flex-wrap items-center gap-x-2.5 gap-y-1">
                                        {r.stock! > 0 && <span className="whitespace-nowrap">{runsOut(today, r.days_left!)}</span>}
                                        <Badge tone={r.tone}>{daysLeft(r)}</Badge>
                                    </span>
                                </td>
                                <td className="py-2.5 text-subtle-foreground max-md:hidden">{suggestionLine(r)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            )}
        </section>
    );
}
