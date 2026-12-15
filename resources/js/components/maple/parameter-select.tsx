import { Field } from '@/components/ui/field';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';

const NONE = '__none__';

/** A list from Master Data > Parameters. Active values only; the record's own value is added so a deactivated one stays readable; `optional` adds an empty choice. */
export function ParameterSelect({ id, label, value, options, onChange, error, optional }: { id: string; label: string; value: string; options: string[]; onChange: (v: string) => void; error?: string; optional?: boolean }) {
    return (
        <Field id={id} label={label} error={error}>
            <Select value={value || (optional ? NONE : '')} onValueChange={(v) => onChange(v === NONE ? '' : v)}>
                <SelectTrigger id={id}>
                    <SelectValue placeholder="Select…" />
                </SelectTrigger>
                <SelectContent>
                    {optional && <SelectItem value={NONE}>None</SelectItem>}
                    {(value && !options.includes(value) ? [...options, value] : options).map((o) => (
                        <SelectItem key={o} value={o}>
                            {o}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        </Field>
    );
}
