import * as React from 'react'

import { cn } from '@/lib/utils'

export function PageHeader({
    title,
    subtitle,
    actions,
    className,
}: {
    title: React.ReactNode
    subtitle?: React.ReactNode
    actions?: React.ReactNode
    className?: string
}) {
    return (
        <div className={cn('flex items-center justify-between gap-4 font-sans', className)}>
            <div className="flex min-w-0 flex-col gap-1">
                <h2 className="text-h3 text-foreground">{title}</h2>
                {subtitle && <p className="text-body text-muted-foreground">{subtitle}</p>}
            </div>
            {actions && <div className="flex shrink-0 items-center gap-3">{actions}</div>}
        </div>
    )
}
