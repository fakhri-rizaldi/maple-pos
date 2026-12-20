import { useForm, usePage } from '@inertiajs/react';
import { Money } from '@/components/maple/money';
import { ParameterSelect } from '@/components/maple/parameter-select';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { lineRows } from '@/lib/bundles';
import type { OrderCard } from '@/types/pos';

/** Statuses at which the kitchen has the order: nothing is voided any more, a restaurant mistake is written off as waste. */
export const IN_KITCHEN: OrderCard['status'][] = ['cooking', 'ready', 'served', 'picked_up'];

/** Before the kitchen starts, a void returns stock. From Cooking on there is no void: "Waste: restaurant mistake" takes the item off the bill and logs its stock as waste, without a PIN. */
export function VoidDialog({ order, lineIds = [], onClose }: { order: OrderCard; lineIds?: number[]; onClose: () => void }) {
    const mistake = IN_KITCHEN.includes(order.status);
    const reasons = usePage<{ mistake_reasons?: string[] }>().props.mistake_reasons ?? [];
    const form = useForm({ line_ids: lineIds, reason: '' });
    const rows = lineRows(order.lines, (l) => l.qty * l.unit_price - l.discount_amount).filter((r) => !r.child); // a bundle is one choice: the server takes it as a whole
    const toggle = (ids: number[]) => form.setData('line_ids', form.data.line_ids.includes(ids[0]) ? form.data.line_ids.filter((x) => !ids.includes(x)) : [...form.data.line_ids, ...ids]);
    const ready = form.data.line_ids.length > 0 && form.data.reason.trim() !== '';
    const verb = mistake ? 'wasted' : 'voided';

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{mistake ? 'Waste: restaurant mistake' : 'Void items'} · {order.number}</DialogTitle>
                    <DialogDescription>{mistake ? 'The kitchen has started: the item leaves the bill and its stock is logged as waste.' : 'Not cooked yet: stock goes back.'}</DialogDescription>
                </DialogHeader>
                <form id="void-form" className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); form.post(`/orders/${order.id}/${mistake ? 'waste-mistake' : 'void'}`, { preserveScroll: true, onSuccess: onClose }); }}>
                    <fieldset className="flex flex-col gap-2">
                        <legend className="mb-1 text-label">{mistake ? 'Items to waste' : 'Items to void'}</legend>
                        {rows.map((r) => {
                            const paid = r.lines.some((l) => l.paid);
                            return (
                                <Checkbox key={r.key} disabled={paid} checked={form.data.line_ids.includes(r.lines[0].id)} onCheckedChange={() => toggle(r.lines.map((l) => l.id))}
                                    label={<span className="flex gap-2">{r.qty}x {r.name} <Money amount={r.amount ?? 0} className="text-muted-foreground" /></span>}
                                    description={[r.bundle && `${mistake ? 'Wastes' : 'Voids'} the whole bundle: ${r.contents}`, paid && (r.bundle ? `Partly paid, cannot be ${verb}` : `Paid, cannot be ${verb}`)].filter(Boolean).join(' · ') || undefined} />
                            );
                        })}
                    </fieldset>
                    {mistake
                        ? <ParameterSelect id="mistake-reason" label="Reason" value={form.data.reason} options={reasons} onChange={(v) => form.setData('reason', v)} error={form.errors.reason} />
                        : <Input label="Reason" maxLength={200} value={form.data.reason} error={form.errors.reason} onChange={(e) => form.setData('reason', e.target.value)} />}
                    {/* Service errors (lines, status) arrive under keys this form does not have. */}
                    {Object.entries(form.errors).filter(([k]) => k !== 'reason').map(([k, e]) => (
                        <p key={k} role="alert" className="text-body-sm text-destructive">{e}</p>
                    ))}
                </form>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>Cancel</Button>
                    <Button type="submit" form="void-form" variant="destructive" disabled={!ready} loading={form.processing}>{mistake ? 'Log as waste' : 'Void'}</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
