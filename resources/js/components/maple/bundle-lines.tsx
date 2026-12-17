import { cn } from '@/lib/utils';

/** What is inside a bundle, under its name in a cart. */
export function PartList({ lines, className }: { lines: string[]; className?: string }) {
    return (
        <ul className={cn('flex flex-col text-caption text-muted-foreground', className)}>
            {lines.map((t, i) => <li key={i}>{t}</li>)}
        </ul>
    );
}
