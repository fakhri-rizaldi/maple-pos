import { Head, router, useForm } from "@inertiajs/react";
import { AuthFrame, stretchedPinCells } from "@/components/maple/auth-frame";
import { PinInput } from "@/components/maple/pin-input";
import { CheckIcon } from "@/components/icons";
import { Button } from "@/components/ui/button";

/** Shown after signing in with a temporary PIN: nothing else opens until the user picks their own. */
export default function ChoosePin() {
    const form = useForm({ current_pin: "", pin: "", pin_confirmation: "" });
    const ready =
        form.data.current_pin.length === 6 && form.data.pin.length === 6 && form.data.pin_confirmation.length === 6;
    const submit = () =>
        ready &&
        form.post("/choose-pin", {
            onError: () => form.setData("pin_confirmation", ""),
        });

    return (
        <>
            <Head title="Choose your PIN" />
            <AuthFrame>
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        submit();
                    }}
                    className="flex w-full max-w-[400px] flex-col gap-4 md:gap-5"
                >
                    <div className="flex flex-col gap-1.5 text-center">
                        <h1 className="text-h1 text-foreground max-md:text-[28px] max-md:leading-[34px]">
                            Choose your own PIN
                        </h1>
                        <p className="text-body text-muted-foreground">
                            You signed in with a temporary PIN. Pick a new
                            6-digit PIN that only you know, different from the
                            temporary one.
                        </p>
                    </div>
                    <PinInput
                        label="Temporary PIN"
                        value={form.data.current_pin}
                        onChange={(v) => form.setData("current_pin", v)}
                        error={!!form.errors.current_pin}
                        helper={form.errors.current_pin}
                        disabled={form.processing}
                        className={stretchedPinCells}
                        autoFocus
                    />
                    <PinInput
                        label="New PIN"
                        value={form.data.pin}
                        onChange={(v) => form.setData("pin", v)}
                        error={!!form.errors.pin}
                        helper={form.errors.pin}
                        disabled={form.processing}
                        className={stretchedPinCells}
                    />
                    <PinInput
                        label="Repeat new PIN"
                        value={form.data.pin_confirmation}
                        onChange={(v) => form.setData("pin_confirmation", v)}
                        disabled={form.processing}
                        className={stretchedPinCells}
                    />
                    <Button
                        type="submit"
                        size="lg"
                        className="w-full"
                        loading={form.processing}
                        disabled={!ready}
                    >
                        <CheckIcon /> Save PIN and continue
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        onClick={() => router.post("/logout")}
                    >
                        Sign out
                    </Button>
                </form>
            </AuthFrame>
        </>
    );
}
