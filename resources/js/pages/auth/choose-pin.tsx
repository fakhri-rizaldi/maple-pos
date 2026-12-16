import { Head, router, useForm } from '@inertiajs/react';
import { Logo } from '@/components/maple/logo';
import { PinInput } from '@/components/maple/pin-input';
import { CheckIcon } from '@/components/icons';
import { Button } from '@/components/ui/button';

/** Shown after signing in with a temporary PIN: nothing else opens until the user picks their own. */
export default function ChoosePin() {
    const form = useForm({ pin: '', pin_confirmation: '' });
    const ready = form.data.pin.length === 6 && form.data.pin_confirmation.length === 6;
    const submit = () => ready && form.post('/choose-pin', { onError: () => form.setData('pin_confirmation', '') });

    return (
        <>
            <Head title="Choose your PIN" />
            <div className="flex min-h-svh flex-col items-center justify-center gap-6 bg-hero bg-[image:var(--gradient-hero-warm)] p-6">
                <Logo variant="full" className="[&_img]:h-[102px]" />
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        submit();
                    }}
                    className="flex w-full max-w-[464px] flex-col gap-5 rounded-[28px] bg-card p-8 shadow-e1"
                >
                    <div className="flex flex-col gap-1.5">
                        <h1 className="text-h1 text-foreground">Choose your own PIN</h1>
                        <p className="text-body text-muted-foreground">You signed in with a temporary PIN. Pick a new 6-digit PIN that only you know, different from the temporary one.</p>
                    </div>
                    <PinInput label="New PIN" value={form.data.pin} onChange={(v) => form.setData('pin', v)} error={!!form.errors.pin} helper={form.errors.pin} disabled={form.processing} autoFocus />
                    <PinInput label="Repeat new PIN" value={form.data.pin_confirmation} onChange={(v) => form.setData('pin_confirmation', v)} disabled={form.processing} />
                    <Button type="submit" size="lg" className="w-full" loading={form.processing} disabled={!ready}>
                        <CheckIcon /> Save PIN and continue
                    </Button>
                    <Button type="button" variant="ghost" onClick={() => router.post('/logout')}>
                        Sign out
                    </Button>
                </form>
            </div>
        </>
    );
}
