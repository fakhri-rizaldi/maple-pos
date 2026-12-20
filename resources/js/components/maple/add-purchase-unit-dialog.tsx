import { useForm } from '@inertiajs/react';
import { FormattedInput } from '@/components/maple/formatted-input';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';

const num = (n: number) => new Intl.NumberFormat('id-ID', { maximumFractionDigits: 3 }).format(n);

/** Adds a purchase unit to an ingredient without leaving the goods receipt; `onAdded` gets the new unit's id. */
export function AddPurchaseUnitDialog({ ingredient, open, onOpenChange, onAdded }: { ingredient: { id: number; name: string; unit: string }; open: boolean; onOpenChange: (o: boolean) => void; onAdded: (unitId: number) => void }) {
    const form = useForm({ name: '', contains_qty: '' });

    return (
        <Dialog open={open} onOpenChange={(o) => (o || form.reset(), form.clearErrors(), onOpenChange(o))}>
            <DialogContent className="pos-touch">
                <form
                    className="grid gap-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        e.stopPropagation(); // the dialog sits inside the receipt form
                        form.post(`/ingredients/${ingredient.id}/purchase-units`, {
                            preserveState: true,
                            preserveScroll: true,
                            only: ['ingredients'],
                            onSuccess: (page) => {
                                const added = (page.props.ingredients as { id: number; purchase_units: { id: number; name: string }[] }[])
                                    .find((i) => i.id === ingredient.id)?.purchase_units.find((u) => u.name === form.data.name.trim());
                                form.reset();
                                onOpenChange(false);
                                added && onAdded(added.id);
                            },
                        });
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>Add purchase unit</DialogTitle>
                        <DialogDescription>
                            {ingredient.name} · counted in {ingredient.unit}
                        </DialogDescription>
                    </DialogHeader>
                    <Input label="Unit name" placeholder="e.g. Box" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} error={form.errors.name} autoFocus />
                    <FormattedInput
                        label="Contains"
                        helper={`How many ${ingredient.unit} one unit holds`}
                        value={form.data.contains_qty}
                        format={(v) => `${num(v)} ${ingredient.unit}`}
                        onValue={(v) => form.setData('contains_qty', v.replace(/[^\d.,]/g, '').replace(',', '.'))}
                        error={form.errors.contains_qty}
                    />
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            Cancel
                        </Button>
                        <Button type="submit" loading={form.processing}>
                            Add unit
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
