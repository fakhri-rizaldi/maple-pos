import { useState } from 'react';
import { QuantityStepper } from '@/components/maple/quantity-stepper';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';

export type TakeawayAsk = { name: string; qty: number; takeaway: boolean; apply: (units: number) => void };

/** Asks how many units of a multi-unit line move to takeaway (or back to dine in), so 1 of 2 identical items can go home. */
export function TakeawayCount({ ask, onClose }: { ask: TakeawayAsk | null; onClose: () => void }) {
    return (
        <Dialog open={ask !== null} onOpenChange={(o) => !o && onClose()}>
            {/* Keyed per line so the stepper starts at 1 each time. */}
            {ask && <Body key={`${ask.name}-${ask.qty}-${ask.takeaway}`} ask={ask} onClose={onClose} />}
        </Dialog>
    );
}

function Body({ ask, onClose }: { ask: TakeawayAsk; onClose: () => void }) {
    const [n, setN] = useState(1);
    const done = (units: number) => (ask.apply(units), onClose());
    const what = ask.takeaway ? 'Takeaway' : 'Dine in';
    return (
        <DialogContent className="pos-touch sm:max-w-[400px]">
            <DialogHeader>
                <DialogTitle>{what} how many?</DialogTitle>
                <DialogDescription>{ask.qty} × {ask.name}</DialogDescription>
            </DialogHeader>
            <div className="flex justify-center py-2">
                <QuantityStepper size="md" value={n} min={1} max={ask.qty} itemLabel={ask.name} className="[&_button]:size-10" onChange={setN} />
            </div>
            <DialogFooter>
                <Button variant="outline" className="max-xl:min-h-10" onClick={() => done(ask.qty)}>All {ask.qty}</Button>
                <Button className="max-xl:min-h-10" onClick={() => done(n)}>{what} {n}</Button>
            </DialogFooter>
        </DialogContent>
    );
}
