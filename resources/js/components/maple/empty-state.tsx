import { AlertIcon, SearchIcon } from '@/components/icons'
import * as React from 'react'

import { cn } from '@/lib/utils'

const tile = {
    'no-data': 'bg-primary-soft text-primary',
    'no-results': 'bg-secondary text-subtle-foreground',
    error: 'bg-destructive/10 text-destructive',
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
            <div aria-hidden="true" className={cn('flex size-14 items-center justify-center rounded-lg [&_svg]:size-6', tile[kind])}>
                {icon ?? fallback ?? <img src="/maple/logo-mark.png" alt="" className="size-8 object-contain" />}
            </div>
            <div className="flex flex-col gap-1">
                <h3 className="text-h4 text-foreground">{title}</h3>
                {description && <p className="text-body text-muted-foreground">{description}</p>}
            </div>
            {action}
        </div>
    )
}
