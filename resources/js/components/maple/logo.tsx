import { usePage } from '@inertiajs/react'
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
    // Settings > General: an uploaded logo replaces the built-in artwork everywhere the app shows its logo.
    const { brand } = usePage().props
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
                src={(full ? brand?.logo_url : brand?.mark_url) ?? (full ? '/maple/logo-full.png' : '/maple/logo-mark.png')}
                alt={brand?.outlet_name ?? ''}
                className={cn(full ? 'h-[120px] w-auto' : 'size-full object-contain', background === 'transparent' && 'drop-shadow-[0_1px_3px_rgb(43_26_18/0.2)]')}
            />
        </span>
    )
}
