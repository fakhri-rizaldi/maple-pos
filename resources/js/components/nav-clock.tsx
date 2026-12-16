import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { ClockIcon } from '@/components/icons';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useSidebar } from '@/components/ui/sidebar';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';

/** Attendance clock of the signed-in user, above the account row: Clock in, or "Since 08:02" + Clock out (confirmed; the longer text does not fit the row). Icon-only sidebars get one icon button. */
export function NavClock() {
    const { attendance } = usePage().props;
    const { isMobile, state } = useSidebar();
    const [confirming, setConfirming] = useState(false);
    const [sending, setSending] = useState(false);
    if (!attendance) return null;

    const compact = !isMobile && state === 'collapsed';
    const post = (url: string, done?: () => void) => {
        setSending(true);
        router.post(url, {}, { preserveScroll: true, onSuccess: done, onFinish: () => setSending(false) });
    };
    const label = attendance.open ? 'Clock out' : 'Clock in';
    const act = () => (attendance.open ? setConfirming(true) : post('/attendance/clock-in'));

    return (
        <>
            {compact ? (
                <Tooltip>
                    <TooltipTrigger asChild>
                        <Button type="button" variant={attendance.open ? 'primary' : 'secondary'} size="icon" className="rounded-full" aria-label={label} disabled={sending} onClick={act}>
                            <ClockIcon />
                        </Button>
                    </TooltipTrigger>
                    <TooltipContent side="right">{attendance.open ? `On shift since ${attendance.since} · Clock out` : 'Clock in'}</TooltipContent>
                </Tooltip>
            ) : (
                <div className="flex items-center gap-2 rounded-xl bg-secondary p-2" data-test="nav-clock">
                    <ClockIcon className="ml-1 size-4 shrink-0 text-muted-foreground" />
                    <span className="min-w-0 flex-1 truncate text-caption text-muted-foreground">{attendance.open ? `Since ${attendance.since}` : 'Not clocked in'}</span>
                    <Button type="button" size="sm" variant={attendance.open ? 'secondary' : 'primary'} disabled={sending} onClick={act}>
                        {label}
                    </Button>
                </div>
            )}
            <Dialog open={confirming} onOpenChange={(o) => !sending && setConfirming(o)}>
                <DialogContent className="sm:max-w-[420px]">
                    <DialogHeader>
                        <DialogTitle>Clock out?</DialogTitle>
                        <DialogDescription>
                            You have been on shift since {attendance.since}.
                            {attendance.cash_shift_open && ' Your cash shift is still open. Clocking out does not close it.'}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button type="button" variant="secondary" disabled={sending} onClick={() => setConfirming(false)}>
                            Cancel
                        </Button>
                        <Button type="button" disabled={sending} onClick={() => post('/attendance/clock-out', () => setConfirming(false))}>
                            Clock out
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
