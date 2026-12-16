import { usePage } from '@inertiajs/react';
import { useState } from 'react';
import { AlertIcon } from '@/components/icons';
import { ClockInDialog } from '@/components/maple/clock-in-dialog';
import { Button } from '@/components/ui/button';

/** Orders need an open cash shift: says so, and lets whoever may open one do it without leaving the POS. */
export function NoShift() {
    const canOpen = usePage().props.auth.user.permissions.includes('pos.shift');
    const [opening, setOpening] = useState(false);

    return (
        <div role="status" className="flex items-center gap-2 rounded-md bg-warning-soft px-3 py-2.5 text-body-sm text-warning">
            <AlertIcon className="size-4 shrink-0" />
            <span className="flex-1">{canOpen ? 'No shift is open. Start one to take orders.' : 'No shift is open. Ask a cashier to start one.'}</span>
            {canOpen && <Button type="button" size="sm" onClick={() => setOpening(true)}>Start shift</Button>}
            {opening && <ClockInDialog onClose={() => setOpening(false)} />}
        </div>
    );
}
