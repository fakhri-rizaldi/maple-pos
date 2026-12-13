import * as React from 'react'

import { cn } from '@/lib/utils'

/**
 * Staff PIN: `length` single-digit cells (digits shown as dots). Digits come from `onChange` so soft
 * keyboards, IME and autofill work; keydown only handles Backspace and arrows; paste fills the cells. `value` is the digit string.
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
    // Handlers read the latest digits: focus moves before React re-renders with the new value.
    const latest = React.useRef(pin)
    latest.current = pin

    const commit = (next: string) => {
        const clean = next.replace(/\D/g, '').slice(0, length)
        latest.current = clean
        onChange(clean)
        if (clean.length === length) onComplete?.(clean)
        return clean
    }
    const focusCell = (i: number) => refs.current[Math.max(0, Math.min(length - 1, i))]?.focus()

    // Takes whatever digits landed in cell i (one key, an IME commit or an autofill burst).
    const onCellChange = (i: number) => (e: React.ChangeEvent<HTMLInputElement>) => {
        const digits = e.target.value.replace(/\D/g, '')
        const old = latest.current[i] ?? ''
        if (!digits) {
            // Some Android IMEs send Backspace as key "Unidentified": the cleared cell only shows up here.
            if (old && e.target.value === '') commit(latest.current.slice(0, i) + latest.current.slice(i + 1))
            return
        }
        // Cell already held a digit and the cursor sat after it: keep only what was added.
        const typed = old && digits.length > 1 ? digits.replace(old, '').slice(-1) || old : digits
        const at = Math.min(i, latest.current.length)
        const next = commit(latest.current.slice(0, at) + typed + latest.current.slice(at + (old ? 1 : 0)))
        focusCell(Math.min(at + typed.length, next.length))
    }

    const onKeyDown = (i: number) => (e: React.KeyboardEvent<HTMLInputElement>) => {
        if (e.key === 'Backspace') {
            e.preventDefault()
            if (latest.current[i]) commit(latest.current.slice(0, i) + latest.current.slice(i + 1))
            else if (i > 0) {
                commit(latest.current.slice(0, i - 1) + latest.current.slice(i))
                focusCell(i - 1)
            }
        } else if (e.key === 'ArrowLeft') {
            e.preventDefault()
            focusCell(i - 1)
        } else if (e.key === 'ArrowRight') {
            e.preventDefault()
            focusCell(i + 1)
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
                <span id={`${id}-label`} className="text-body-strong text-foreground">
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
                        autoFocus={autoFocus && i === 0}
                        aria-label={`Digit ${i + 1} of ${length}`}
                        aria-invalid={error || undefined}
                        aria-describedby={helper ? `${id}-helper` : undefined}
                        disabled={disabled}
                        value={pin[i] ?? ''}
                        onChange={onCellChange(i)}
                        onKeyDown={onKeyDown(i)}
                        onPaste={onPaste}
                        onFocus={(e) => {
                            // Never leave a gap: focus jumps to the first empty cell.
                            if (i > latest.current.length) focusCell(latest.current.length)
                            else e.currentTarget.select()
                        }}
                        className={cn(
                            'h-14 w-12 rounded-md border border-input bg-card text-center font-sans text-[32px] leading-none text-foreground caret-primary outline-none transition-colors focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/30 disabled:pointer-events-none',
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
