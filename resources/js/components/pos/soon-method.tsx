import { CardIcon, QrIcon } from '@/components/icons';
import { cn } from '@/lib/utils';

type Method = 'QRIS' | 'Debit';

/** Payment methods of the design that are not switched on yet (cash only for now): visible, never selectable. */
export function SoonRow({ label }: { label: Method }) {
    return (
        <button type="button" role="radio" aria-checked={false} disabled className="flex h-[50px] shrink-0 items-center gap-2.5 rounded-md border bg-card p-3.5 text-left text-body text-muted-foreground">
            <span className="size-5 shrink-0 rounded-full border-[1.5px] border-input bg-card" /> {label}
            <span className="ml-auto text-caption">Coming soon</span>
        </button>
    );
}

export function SoonTile({ label }: { label: Method }) {
    const Icon = label === 'QRIS' ? QrIcon : CardIcon;

    return (
        <button type="button" role="radio" aria-checked={false} disabled className="flex flex-col items-start gap-2 rounded-lg border bg-card p-[17px] text-left text-muted-foreground">
            <span className={cn('grid size-10 place-items-center rounded-full opacity-60', label === 'QRIS' ? 'bg-info-soft text-info' : 'bg-primary-soft text-primary')}><Icon size={20} /></span>
            <span className="text-body-strong">{label}</span>
            <span className="text-caption">Coming soon</span>
        </button>
    );
}
