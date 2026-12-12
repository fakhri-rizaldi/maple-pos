import { cva } from 'class-variance-authority'
import * as React from 'react'

import { cn } from '@/lib/utils'

const iconTone = cva('flex size-12 shrink-0 items-center justify-center rounded-full [&_svg]:size-6', {
    variants: {
        tone: {
            maple: 'bg-maple-100 text-maple-600 dark:bg-maple-900 dark:text-maple-300',
            orange: 'bg-orange-100 text-orange-500 dark:bg-orange-900 dark:text-orange-300',
            amber: 'bg-warning-100 text-warning-400 dark:bg-warning-900 dark:text-warning-300',
            plum: 'bg-info-100 text-info-700 dark:bg-info-900 dark:text-info-300',
            crimson: 'bg-crimson-100 text-crimson-600 dark:bg-crimson-900 dark:text-crimson-300',
            leaf: 'bg-success-100 text-success-700 dark:bg-success-900 dark:text-success-300',
        },
    },
    defaultVariants: { tone: 'maple' },
})

type Tone = NonNullable<Parameters<typeof iconTone>[0]>['tone']

/** Strip stat: icon circle, label, figure and an optional helper (e.g. a trend). */
export function StatCard({
    label,
    value,
    helper,
    tone,
    icon,
    className,
}: {
    label: React.ReactNode
    value: React.ReactNode
    helper?: React.ReactNode
    tone?: Tone
    icon?: React.ReactNode
    className?: string
}) {
    return (
        <div className={cn('flex h-[90px] items-center gap-3.5 rounded-lg bg-card pr-3 pl-4 text-card-foreground shadow-e1', className)}>
            {icon && (
                <span aria-hidden="true" className={iconTone({ tone })}>
                    {icon}
                </span>
            )}
            <div className="min-w-0">
                <span className="block text-body-sm text-subtle-foreground">{label}</span>
                <span className="text-h2">{value}</span>
                {helper && <span className="ml-1.5 text-overline font-normal text-subtle-foreground">{helper}</span>}
            </div>
        </div>
    )
}
