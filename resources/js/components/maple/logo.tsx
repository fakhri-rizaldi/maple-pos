import { cn } from '@/lib/utils'

/** Maple logo: `full` artwork or `mark` only, on a transparent or bark `tile` background. */
export function Logo({
    variant = 'mark',
    background = 'transparent',
    className,
}: {
    variant?: 'full' | 'mark'
    background?: 'transparent' | 'tile'
    className?: string
}) {
    const full = variant === 'full'
    return (
        <span
            className={cn(
                'inline-flex shrink-0 items-center justify-center',
                !full && 'size-12',
                background === 'tile' && (full ? 'rounded-xl bg-inverse px-3 py-2' : 'rounded-md bg-inverse p-1'),
                className,
            )}
        >
            <img
                src={full ? '/maple/logo-full.png' : '/maple/logo-mark.png'}
                alt="The Maple Board Game Cafe"
                className={cn(full ? 'h-[120px] w-auto' : 'size-full object-contain', background === 'transparent' && 'drop-shadow-[0_1px_3px_rgb(43_26_18/0.2)]')}
            />
        </span>
    )
}
