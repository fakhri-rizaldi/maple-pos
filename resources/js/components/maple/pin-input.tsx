import * as React from 'react'

import { cn } from '@/lib/utils'

/**
 * Staff PIN: `length` single-digit cells (digits shown as dots). Typing advances, Backspace clears
 * and goes back, arrows move, a pasted PIN fills the cells. `value` is the digit string.
 */
export function PinInput({
    length = 6,
    value,
    onChange,
    onComplete,
    error,
    label,
    helper,
    disabled,
    autoFocus,
    className,
}: {
    length?: number
    value: string
    onChange: (value: string) => void
    onComplete?: (value: string) => void
    error?: boolean
    label?: React.ReactNode
    helper?: React.ReactNode
    disabled?: boolean
    autoFocus?: boolean
    className?: string
}) {
    const id = React.useId()
    const refs = React.useRef<Array<HTMLInputElement | null>>([])
    const pin = value.slice(0, length)

    const commit = (next: string) => {
        const clean = next.replace(/\D/g, '').slice(0, length)
        onChange(clean)
        if (clean.length === length) onComplete?.(clean)
        return clean
    }
    const focusCell = (i: number) => refs.current[Math.max(0, Math.min(length - 1, i))]?.focus()

    const onKeyDown = (i: number) => (e: React.KeyboardEvent<HTMLInputElement>) => {
        if (e.key === 'Backspace') {
            e.preventDefault()
            if (pin[i]) commit(pin.slice(0, i) + pin.slice(i + 1))
            else if (i > 0) {
                commit(pin.slice(0, i - 1) + pin.slice(i))
                focusCell(i - 1)
            }
        } else if (e.key === 'ArrowLeft') {
            e.preventDefault()
            focusCell(i - 1)
        } else if (e.key === 'ArrowRight') {
            e.preventDefault()
            focusCell(i + 1)
        } else if (/^\d$/.test(e.key)) {
            e.preventDefault()
            const at = Math.min(i, pin.length)
            const next = commit(pin.slice(0, at) + e.key + pin.slice(at + 1))
            focusCell(Math.min(at + 1, next.length))
        }
    }

    const onPaste = (e: React.ClipboardEvent<HTMLInputElement>) => {
        const digits = e.clipboardData.getData('text').replace(/\D/g, '')
        if (!digits) return
        e.preventDefault()
        focusCell(commit(digits).length)
    }

    return (
        <div role="group" aria-labelledby={label ? `${id}-label` : undefined} className={cn('flex flex-col gap-2 font-sans', disabled && 'opacity-50', className)}>
            {label && (
                <span id={`${id}-label`} className="text-body-sm font-medium text-foreground">
                    {label}
                </span>
            )}
            <div className="flex gap-2.5">
                {Array.from({ length }, (_, i) => (
                    <input
                        key={i}
                        ref={(el) => {
                            refs.current[i] = el
                        }}
                        type="password"
                        inputMode="numeric"
                        autoComplete="off"
                        maxLength={1}
                        autoFocus={autoFocus && i === 0}
                        aria-label={`Digit ${i + 1} of ${length}`}
                        aria-invalid={error || undefined}
                        aria-describedby={helper ? `${id}-helper` : undefined}
                        disabled={disabled}
                        value={pin[i] ?? ''}
                        onChange={() => {}}
                        onKeyDown={onKeyDown(i)}
                        onPaste={onPaste}
                        onFocus={(e) => {
                            // Never leave a gap: focus jumps to the first empty cell.
                            if (i > pin.length) focusCell(pin.length)
                            else e.currentTarget.select()
                        }}
                        className={cn(
                            'h-14 w-12 rounded-md border border-input bg-card text-center font-sans text-h3 text-foreground caret-primary outline-none transition-colors focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/30 disabled:pointer-events-none',
                            error && 'border-destructive focus-visible:border-destructive focus-visible:ring-destructive/30',
                        )}
                    />
                ))}
            </div>
            {helper && (
                <span id={`${id}-helper`} className={cn('text-caption', error ? 'text-destructive' : 'text-muted-foreground')}>
                    {helper}
                </span>
            )}
        </div>
    )
}
