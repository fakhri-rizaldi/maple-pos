import { useForm } from '@inertiajs/react';
import { Money } from '@/components/maple/money';
import { PinInput } from '@/components/maple/pin-input';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { lineRows } from '@/lib/bundles';
import type { OrderCard } from '@/types/pos';

/** Before the kitchen starts, a void returns stock; from Cooking on it is waste and needs a PIN from a user who can approve voids. */
export function VoidDialog({ order, onClose }: { order: OrderCard; onClose: () => void }) {
    const afterKitchen = !['waiting', 'pending'].includes(order.status);
    const form = useForm({ line_ids: [] as number[], reason: '', approver_username: '', approver_pin: '' });
    const rows = lineRows(order.lines, (l) => l.qty * l.unit_price).filter((r) => !r.child); // a bundle is one choice: the server voids it as a whole
    const toggle = (ids: number[]) => form.setData('line_ids', form.data.line_ids.includes(ids[0]) ? form.data.line_ids.filter((x) => !ids.includes(x)) : [...form.data.line_ids, ...ids]);
    const ready = form.data.line_ids.length > 0 && form.data.reason.trim() !== '' && (!afterKitchen || (form.data.approver_username.trim() !== '' && form.data.approver_pin.length === 6));

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Void items · {order.number}</DialogTitle>
                    <DialogDescription>{afterKitchen ? 'The kitchen has started: stock is written off as waste and a supervisor PIN is needed.' : 'Not cooked yet: stock goes back.'}</DialogDescription>
                </DialogHeader>
                <form id="void-form" className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); form.post(`/orders/${order.id}/void`, { preserveScroll: true, onSuccess: onClose }); }}>
                    <fieldset className="flex flex-col gap-2">
                        <legend className="mb-1 text-label">Items to void</legend>
                        {rows.map((r) => {
                            const paid = r.lines.some((l) => l.paid);
                            return (
                                <Checkbox key={r.key} disabled={paid} checked={form.data.line_ids.includes(r.lines[0].id)} onCheckedChange={() => toggle(r.lines.map((l) => l.id))}
                                    label={<span className="flex gap-2">{r.qty}x {r.name} <Money amount={r.amount ?? 0} className="text-muted-foreground" /></span>}
                                    description={[r.bundle && `Voids the whole bundle: ${r.lines.map((l) => `${l.qty}x ${l.name}`).join(', ')}`, paid && (r.bundle ? 'Partly paid, cannot be voided' : 'Paid, cannot be voided')].filter(Boolean).join(' · ') || undefined} />
                            );
                        })}
                    </fieldset>
                    <Input label="Reason" maxLength={200} value={form.data.reason} error={form.errors.reason} onChange={(e) => form.setData('reason', e.target.value)} />
                    {afterKitchen && (
                        <div className="grid gap-3 rounded-lg bg-secondary/60 p-3">
                            <Input label="Approver username" autoComplete="off" value={form.data.approver_username} error={form.errors.approver_username}
                                onChange={(e) => form.setData('approver_username', e.target.value)} />
                            <PinInput label="Approver PIN" value={form.data.approver_pin} error={!!form.errors.approver_pin} helper={form.errors.approver_pin}
                                onChange={(v) => form.setData('approver_pin', v)} />
                        </div>
                    )}
                    {/* Service errors (lines, status) arrive under keys this form does not have. */}
                    {Object.entries(form.errors).filter(([k]) => !['reason', 'approver_username', 'approver_pin'].includes(k)).map(([k, e]) => (
                        <p key={k} role="alert" className="text-body-sm text-destructive">{e}</p>
                    ))}
                </form>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>Cancel</Button>
                    <Button type="submit" form="void-form" variant="destructive" disabled={!ready} loading={form.processing}>Void</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
