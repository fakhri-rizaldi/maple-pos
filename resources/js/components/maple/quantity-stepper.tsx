import { MinusIcon, PlusIcon } from '@/components/icons'
import * as React from 'react'

import { cn } from '@/lib/utils'

const step =
    'flex shrink-0 items-center justify-center rounded-full outline-none transition-colors focus-visible:ring-3 focus-visible:ring-ring/30 disabled:pointer-events-none'

export function QuantityStepper({
    value,
    onChange,
    min = 0,
    max = 99,
    itemLabel = 'item',
    size = 'sm',
    disabled,
    className,
}: {
    value: number
    onChange: (value: number) => void
    min?: number
    max?: number
    itemLabel?: string
    size?: 'sm' | 'md'
    disabled?: boolean
    className?: string
}) {
    const set = (next: number) => onChange(Math.min(max, Math.max(min, next)))
    return (
        <div
            role="group"
            aria-label={`Quantity of ${itemLabel}`}
            className={cn(
                'inline-flex items-center rounded-full bg-secondary p-0.5 text-foreground',
                size === 'sm' ? 'h-[26px] gap-2 text-body-sm font-semibold [&_button]:size-[22px] [&_svg]:size-3' : 'h-9 gap-3 text-[14px] font-semibold [&_button]:size-8 [&_svg]:size-4',
                disabled && 'opacity-50',
                className,
            )}
        >
            <button type="button" aria-label={`Remove one ${itemLabel}`} disabled={disabled || value <= min} onClick={() => set(value - 1)} className={cn(step, 'bg-card hover:bg-accent hover:text-accent-foreground', !disabled && value <= min && 'opacity-50')}>
                <MinusIcon />
            </button>
            <output aria-live="polite" className="text-center tabular-nums">
                {value}
            </output>
            <button type="button" aria-label={`Add one ${itemLabel}`} disabled={disabled || value >= max} onClick={() => set(value + 1)} className={cn(step, 'bg-primary text-primary-foreground hover:bg-primary-hover', !disabled && value >= max && 'opacity-50')}>
                <PlusIcon />
            </button>
        </div>
    )
}
