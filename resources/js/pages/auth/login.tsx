import { Head, useForm, usePage } from "@inertiajs/react";
import type { FormEvent } from "react";
import { AuthFrame, stretchedPinCells } from "@/components/maple/auth-frame";
import { PinInput } from "@/components/maple/pin-input";
import { ArrowRightIcon, UserIcon, XCircleIcon } from "@/components/icons";
import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { store } from "@/routes/login";

export default function Login() {
    const { name } = usePage().props;
    const form = useForm({ username: "", pin: "", remember: false });
    const { errors } = form;
    const wrongPin = errors.pin?.startsWith("Incorrect PIN");

    const submit = (e?: FormEvent) => {
        e?.preventDefault();
        form.submit(store(), { onError: () => form.setData("pin", "") });
    };

    // Fewer than 6 digits: send the user to the PIN cells instead of posting.
    const onSubmit = (e: FormEvent) => {
        e.preventDefault();
        if (form.data.pin.length === 6) submit();
        else
            document
                .querySelector<HTMLInputElement>(
                    'input[aria-label="Digit 1 of 6"]',
                )
                ?.focus();
    };

    return (
        <>
            <Head title="Log in" />
            <AuthFrame>
                <form
                    onSubmit={onSubmit}
                    className="flex w-full max-w-[400px] flex-col gap-4 md:gap-5"
                >
                    <div className="flex flex-col gap-2 text-center">
                        <h1 className="text-h1 text-foreground max-md:text-[28px] max-md:leading-[34px]">
                            Welcome back
                        </h1>
                        <p className="text-[14px] leading-5 text-muted-foreground">
                            Sign in to {name} with your username and 6-digit
                            PIN.
                        </p>
                    </div>

                    {errors.pin && (
                        <Alert
                            variant="destructive"
                            data-test="login-error"
                            className="gap-x-2 rounded-xl border-0 bg-error-100 px-4 py-3.5"
                        >
                            <XCircleIcon />
                            <AlertTitle className="text-body-strong text-error-700">
                                {wrongPin ? "Incorrect PIN" : errors.pin}
                            </AlertTitle>
                            {wrongPin && (
                                <AlertDescription className="text-body-sm text-foreground!">
                                    Check your PIN and try again. The account
                                    locks after 5 failed attempts.
                                </AlertDescription>
                            )}
                        </Alert>
                    )}

                    <div className="flex flex-col gap-1.5">
                        <Label htmlFor="username" className="text-body-strong">
                            Username
                        </Label>
                        <div className="relative">
                            <UserIcon
                                className="pointer-events-none absolute top-1/2 left-3.5 size-3.5 -translate-y-1/2 text-muted-foreground"
                                aria-hidden
                            />
                            <Input
                                id="username"
                                name="username"
                                value={form.data.username}
                                onChange={(e) =>
                                    form.setData("username", e.target.value)
                                }
                                error={errors.username}
                                placeholder="Enter your username"
                                autoComplete="username"
                                autoCapitalize="none"
                                autoCorrect="off"
                                spellCheck={false}
                                autoFocus
                                required
                                className="h-12 rounded-xl pl-[42px] text-[15px]"
                            />
                        </div>
                    </div>
                    <PinInput
                        label={
                            <span className="flex items-baseline justify-between text-body-strong">
                                PIN{" "}
                                <span className="text-caption font-normal text-muted-foreground">
                                    6 digits
                                </span>
                            </span>
                        }
                        value={form.data.pin}
                        onChange={(pin) => form.setData("pin", pin)}
                        onComplete={() => form.data.username && submit()}
                        error={Boolean(errors.pin)}
                        className={stretchedPinCells}
                        disabled={form.processing}
                    />

                    <div className="flex h-7 items-center">
                        <div className="flex items-center gap-2.5">
                            <Checkbox
                                id="remember"
                                checked={form.data.remember}
                                onCheckedChange={(v) =>
                                    form.setData("remember", v === true)
                                }
                                className="size-[22px] rounded-[6px]"
                            />
                            <Label
                                htmlFor="remember"
                                className="text-[14px] leading-5 font-normal"
                            >
                                Remember this device
                            </Label>
                        </div>
                    </div>

                    <Button
                        type="submit"
                        size="lg"
                        className="h-12 w-full text-[15px] font-semibold"
                        loading={form.processing}
                        data-test="login-button"
                    >
                        {form.processing ? "Signing in..." : "Sign In"}
                        {!form.processing && <ArrowRightIcon />}
                    </Button>
                    <p className="text-center text-caption leading-[18px] text-muted-foreground">
                        Forgot your PIN? Ask the outlet manager to reset it.
                    </p>
                </form>
            </AuthFrame>
        </>
    );
}
