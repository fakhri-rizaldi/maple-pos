import { router } from "@inertiajs/react";
import { useRef, useState } from "react";
import { ClockIcon } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { formatRupiah } from "@/lib/money";
import { uuid } from "@/lib/utils";

const QUICK_CASH = [300_000, 500_000, 1_000_000];

export function CashInput({
    label,
    value,
    onChange,
    error,
}: {
    label: string;
    value: number | null;
    onChange: (n: number | null) => void;
    error?: string;
}) {
    return (
        <Input
            label={label}
            inputMode="numeric"
            placeholder="Rp 0"
            value={value === null ? "" : formatRupiah(value)}
            error={error}
            onChange={(e) => {
                const digits = e.target.value.replace(/\D/g, "").slice(0, 10);
                onChange(
                    digits ? Math.min(Number(digits), 2_000_000_000) : null,
                );
            }}
        />
    );
}

/** Opens the cash shift; used by the dashboard and by the POS when no shift is open. */
export function ClockInDialog({ onClose }: { onClose: () => void }) {
    const [cash, setCash] = useState<number | null>(null);
    const [error, setError] = useState<string>();
    const [sending, setSending] = useState(false);
    const key = useRef<string | null>(null); // a retry of the same count reuses its key

    const submit = () => {
        if (cash === null) return setError("Enter the cash in the drawer, or 0");
        key.current ??= uuid();
        setSending(true);
        setError(undefined);
        router.post(
            "/shifts",
            { idempotency_key: key.current, opening_cash: cash },
            {
                preserveScroll: true,
                onSuccess: onClose,
                onError: (e) =>
                    setError(e.opening_cash ?? e.shift ?? e.idempotency_key),
                onFinish: () => setSending(false),
            },
        );
    };
    const pick = (n: number | null) => {
        key.current = null;
        setError(undefined);
        setCash(n);
    };

    return (
        <Dialog open onOpenChange={(o) => !o && !sending && onClose()}>
            <DialogContent close={false} className="pos-touch sm:max-w-[440px]">
                <DialogHeader>
                    <DialogTitle>Start shift</DialogTitle>
                    <DialogDescription>
                        Count the cash before you start. It is the starting
                        point for the Close Shift count.
                    </DialogDescription>
                </DialogHeader>
                <CashInput
                    label="Opening cash in the drawer"
                    value={cash}
                    onChange={pick}
                    error={error}
                />
                <div className="flex flex-wrap gap-2">
                    {QUICK_CASH.map((n) => (
                        <Button
                            key={n}
                            type="button"
                            size="sm"
                            variant="secondary"
                            onClick={() => pick(n)}
                        >
                            {formatRupiah(n)}
                        </Button>
                    ))}
                </div>
                <DialogFooter>
                    <Button
                        variant="secondary"
                        onClick={onClose}
                        disabled={sending}
                    >
                        Cancel
                    </Button>
                    <Button
                        onClick={submit}
                        disabled={sending}
                    >
                        <ClockIcon /> Start shift
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
