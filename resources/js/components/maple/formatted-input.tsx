import { useState, type ComponentProps } from 'react';
import { Input } from '@/components/ui/input';

/** A text field that reads as "1.000 g" or "80%" at rest and as the bare number while it is being typed. */
export function FormattedInput({ value, format, onValue, onFocus, onBlur, ...props }: Omit<ComponentProps<typeof Input>, 'value' | 'onChange'> & { value: number | string | null; format: (v: number) => string; onValue: (raw: string) => void }) {
    const [focused, setFocused] = useState(false);
    const empty = value === null || value === '';
    return (
        <Input
            {...props}
            inputMode="decimal"
            value={focused || empty ? (value ?? '') : format(Number(value))}
            onChange={(e) => onValue(e.target.value)}
            onFocus={(e) => (setFocused(true), onFocus?.(e))}
            onBlur={(e) => (setFocused(false), onBlur?.(e))}
        />
    );
}
