import { AlertIcon, SearchIcon } from '@/components/icons'
import * as React from 'react'

import { cn } from '@/lib/utils'

/** The brand leaf on the maple gradient (--gradient-maple-leaf), 32px. */
function MapleLeaf() {
    const id = React.useId()
    return (
        <svg viewBox="0 0 100 100" className="size-8">
            <defs>
                <linearGradient id={id} x1="0" y1="0" x2="1" y2="1">
                    <stop offset="0" stopColor="#F0A040" />
                    <stop offset=".55" stopColor="#D4512B" />
                    <stop offset="1" stopColor="#932C15" />
                </linearGradient>
            </defs>
            <path fill={`url(#${id})`} d="M50 4 L58 24 L70 18 L66 40 L86 30 L80 46 L96 50 L78 62 L84 72 L60 70 L56 82 L52 82 L52 96 L48 96 L48 82 L44 82 L40 70 L16 72 L22 62 L4 50 L20 46 L14 30 L34 40 L30 18 L42 24 Z" />
        </svg>
    )
}

const tile = {
    'no-data': 'bg-primary-soft text-primary',
    'no-results': 'bg-secondary text-subtle-foreground',
    error: 'bg-secondary text-destructive',
}

export function EmptyState({
    kind = 'no-data',
    title,
    description,
    action,
    icon,
    className,
}: {
    kind?: keyof typeof tile
    title: React.ReactNode
    description?: React.ReactNode
    /** One button: primary for no data, secondary Retry for errors. */
    action?: React.ReactNode
    icon?: React.ReactNode
    className?: string
}) {
    const fallback = kind === 'no-results' ? <SearchIcon /> : kind === 'error' ? <AlertIcon /> : null
    return (
        <div className={cn('flex flex-col items-center justify-center gap-3 px-6 py-8 text-center font-sans', className)}>
            <div aria-hidden="true" className={cn('flex size-16 items-center justify-center rounded-lg [&_svg]:size-6', tile[kind])}>
                {icon ?? fallback ?? <MapleLeaf />}
            </div>
            <div className="flex flex-col gap-3">
                <h3 className="text-h4 text-foreground">{title}</h3>
                {description && <p className="text-body text-muted-foreground">{description}</p>}
            </div>
            {action}
        </div>
    )
}
