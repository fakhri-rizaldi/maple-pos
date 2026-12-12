import { cva, type VariantProps } from 'class-variance-authority'
import * as React from 'react'

import { cn } from '@/lib/utils'

const iconButtonVariants = cva(
    'inline-flex shrink-0 items-center justify-center rounded-full transition-colors outline-none select-none focus-visible:ring-3 focus-visible:ring-ring/30 disabled:pointer-events-none disabled:opacity-50 [&_svg]:pointer-events-none [&_svg]:shrink-0',
    {
        variants: {
            variant: {
                solid: 'bg-primary text-primary-foreground hover:bg-primary-hover active:bg-maple-800',
                soft: 'bg-card text-foreground hover:bg-accent hover:text-accent-foreground active:bg-maple-200 dark:active:bg-maple-900',
                outline: 'border border-border bg-card text-foreground hover:bg-accent hover:text-accent-foreground active:bg-maple-200 dark:active:bg-maple-900',
                ghost: 'text-foreground hover:bg-accent hover:text-accent-foreground active:bg-maple-200 dark:active:bg-maple-900',
            },
            size: {
                sm: 'size-6 [&_svg]:size-3.5',
                md: 'size-9 [&_svg]:size-5',
                lg: 'size-12 [&_svg]:size-6',
            },
        },
        defaultVariants: { variant: 'soft', size: 'md' },
    },
)

export function IconButton({
    className,
    variant,
    size,
    icon,
    type = 'button',
    ...props
}: Omit<React.ComponentProps<'button'>, 'children'> &
    VariantProps<typeof iconButtonVariants> & {
        icon: React.ReactNode
        /** Required: an icon-only control has no visible label. */
        'aria-label': string
    }) {
    return (
        <button type={type} className={cn(iconButtonVariants({ variant, size }), className)} {...props}>
            {icon}
        </button>
    )
}
