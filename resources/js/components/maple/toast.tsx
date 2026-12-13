import * as React from 'react'

import { cn } from '@/lib/utils'

const dot = { neutral: 'bg-neutral-400', success: 'bg-success-300', warning: 'bg-warning-300', danger: 'bg-error-400' }

export type ToastTone = keyof typeof dot

export function ToastDot({ tone = 'neutral' }: { tone?: ToastTone }) {
    return <span aria-hidden="true" className={cn('size-2 shrink-0 rounded-full', dot[tone])} />
}

/** The look every toast shares; the Toaster applies it to Sonner's own markup. */
export const toastSurface = 'gap-3! rounded-md px-4! py-3! font-sans text-body shadow-e3'

/** Static toast: tone dot, message and an optional action. Sonner renders the live ones with the same surface. */
export function Toast({ tone, action, children }: { tone?: ToastTone; action?: React.ReactNode; children: React.ReactNode }) {
    return (
        <div role="status" className="flex items-center gap-3 rounded-md bg-inverse px-4 py-3 font-sans text-body text-inverse-foreground shadow-e3">
            <ToastDot tone={tone} />
            {children}
            {action && <span className="text-button text-maple-300">{action}</span>}
        </div>
    )
}
