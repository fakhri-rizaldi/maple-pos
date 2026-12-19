import { CardIcon, QrIcon } from '@/components/icons';
import { formatRupiah } from '@/lib/money';
import { cn } from '@/lib/utils';

type Method = 'QRIS' | 'Debit';

/** QRIS and Debit of the design. Debit is not switched on yet (never selectable); QRIS becomes selectable with `onSelect` once the shop has saved its image. */
export function SoonRow({ label, onSelect, selected }: { label: Method; onSelect?: () => void; selected?: boolean }) {
    if (onSelect) {
        return (
            <button type="button" role="radio" aria-checked={!!selected} onClick={onSelect}
                className={cn('flex h-[50px] shrink-0 items-center gap-2.5 rounded-md p-3.5 text-left text-body outline-none focus-visible:ring-3 focus-visible:ring-ring/30', selected ? 'border-2 border-primary bg-accent' : 'border bg-card')}>
                <span className={cn('size-5 shrink-0 rounded-full bg-card', selected ? 'border-[6px] border-primary' : 'border-[1.5px] border-input')} /> {label}
            </button>
        );
    }
    return (
        <button type="button" role="radio" aria-checked={false} disabled className="flex h-[50px] shrink-0 items-center gap-2.5 rounded-md border bg-card p-3.5 text-left text-body text-muted-foreground">
            <span className="size-5 shrink-0 rounded-full border-[1.5px] border-input bg-card" /> {label}
            <span className="ml-auto text-caption">Coming soon</span>
        </button>
    );
}

export function SoonTile({ label, onSelect, selected }: { label: Method; onSelect?: () => void; selected?: boolean }) {
    const Icon = label === 'QRIS' ? QrIcon : CardIcon;
    if (onSelect) {
        return (
            <button type="button" role="radio" aria-checked={!!selected} onClick={onSelect}
                className={cn('flex flex-col items-start gap-2 rounded-lg p-4 text-left outline-none focus-visible:ring-3 focus-visible:ring-ring/30', selected ? 'border-2 border-primary bg-accent' : 'border bg-card')}>
                <span className="grid size-10 place-items-center rounded-full bg-info-soft text-info"><Icon size={20} /></span>
                <span className="text-body-strong">{label}</span>
                <span className="text-caption text-muted-foreground">Show the code</span>
            </button>
        );
    }

    return (
        <button type="button" role="radio" aria-checked={false} disabled className="flex flex-col items-start gap-2 rounded-lg border bg-card p-[17px] text-left text-muted-foreground">
            <span className={cn('grid size-10 place-items-center rounded-full opacity-60', label === 'QRIS' ? 'bg-info-soft text-info' : 'bg-primary-soft text-primary')}><Icon size={20} /></span>
            <span className="text-body-strong">{label}</span>
            <span className="text-caption">Coming soon</span>
        </button>
    );
}

/** The shop's QRIS code with the exact amount the guest must pay; the cashier checks the guest's phone, then taps Payment received. */
export function QrisPanel({ url, total }: { url: string; total: number }) {
    return (
        <div className="flex flex-col items-center gap-3">
            <img src={url} alt="QRIS code" className="max-h-[300px] max-w-full rounded-lg border object-contain" />
            <p className="text-body-strong">Pay exactly {formatRupiah(total)}</p>
        </div>
    );
}
