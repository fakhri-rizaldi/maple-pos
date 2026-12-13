import { Head, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Logo } from '@/components/maple/logo';
import { PinInput } from '@/components/maple/pin-input';
import { ArrowRight, CircleX, TriangleAlert, User } from 'lucide-react';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { store } from '@/routes/login';

export default function Login() {
    const form = useForm({ username: '', pin: '', remember: false });
    const { errors } = form;

    const submit = (e?: FormEvent) => {
        e?.preventDefault();
        form.submit(store(), { onError: () => form.setData('pin', '') });
    };

    return (
        <>
            <Head title="Log in" />
            <div className="relative flex min-h-svh flex-col items-center justify-center gap-6 overflow-hidden bg-hero bg-[image:var(--gradient-hero-warm)] p-6 xl:grid xl:grid-cols-[minmax(0,688fr)_minmax(0,720fr)] xl:gap-0 xl:bg-background xl:bg-none xl:p-4">
                <aside className="relative hidden h-full flex-col gap-6 overflow-hidden rounded-[28px] bg-[image:var(--gradient-hero-warm)] p-10 xl:flex">
                    <Logo variant="full" className="self-start [&_img]:h-[139px]" />
                    <MapleLeaf className="absolute top-[53px] right-[41px] size-[56px] rotate-[10deg]" />
                    <MapleLeaf className="absolute top-[158px] left-[490px] size-[30px] -rotate-12" />
                    <h2 className="mt-[38px] text-display text-foreground">
                        Good Food,
                        <br />
                        Good <span className="text-link">Mood!</span>
                    </h2>
                    <p className="text-body-lg text-foreground">Take orders, run the kitchen and close the till from one screen.</p>
                    <img
                        src="/images/hero-food.png"
                        alt="A bowl of spiced rice with grilled chicken"
                        className="mt-auto h-[342px] w-full rounded-[20px] object-cover shadow-md"
                    />
                </aside>

                <Logo variant="full" className="xl:hidden [&_img]:h-[102px]" />
                <MapleLeaf className="absolute top-[60px] right-[78px] size-[62px] rotate-[8deg] xl:hidden" />
                <MapleLeaf className="absolute bottom-[130px] left-[72px] size-[48px] -rotate-12 xl:hidden" />
                <MapleLeaf className="absolute right-[50px] bottom-[104px] size-[32px] rotate-12 xl:hidden" />
                <main className="flex w-full max-w-[464px] flex-col gap-5 rounded-[28px] bg-card p-8 shadow-e1 xl:max-w-none xl:items-center xl:justify-center xl:bg-transparent xl:p-0 xl:shadow-none">
                    <form onSubmit={submit} className="flex w-full max-w-[400px] flex-col gap-5">
                        <div className="flex flex-col gap-1.5">
                            <h1 className="text-h1 text-foreground">Welcome back</h1>
                            <p className="text-body text-muted-foreground">
                                Sign in to Maple POS with your username and 6-digit PIN.
                            </p>
                        </div>

                        {errors.pin && (
                            <Alert variant="destructive" data-test="login-error" className="gap-x-2 rounded-xl border-0 bg-error-100 px-4 py-3.5">
                                <CircleX />
                                <AlertTitle className="text-body-strong text-error-700">{errors.pin}</AlertTitle>
                                {errors.pin === 'Incorrect PIN' && (
                                    <AlertDescription className="text-body-sm text-foreground">
                                        Check your PIN and try again. The account locks after 5 failed attempts.
                                    </AlertDescription>
                                )}
                            </Alert>
                        )}

                        <div className="flex flex-col gap-1.5">
                            <Label htmlFor="username" className="text-body-strong">
                                Username
                            </Label>
                            <div className="relative">
                                <User className="pointer-events-none absolute top-1/2 left-3.5 size-3.5 -translate-y-1/2 text-muted-foreground" aria-hidden />
                                <Input
                                    id="username"
                                    name="username"
                                    value={form.data.username}
                                    onChange={(e) => form.setData('username', e.target.value)}
                                    error={errors.username}
                                    placeholder="Enter your username"
                                    autoComplete="username"
                                    autoCapitalize="none"
                                    autoCorrect="off"
                                    spellCheck={false}
                                    autoFocus
                                    required
                                    className="h-11 rounded-xl border-input/50 pl-9"
                                />
                            </div>
                        </div>
                        <PinInput
                            label={
                                <span className="flex w-[338px] items-baseline justify-between text-body-strong">
                                    PIN <span className="text-caption font-normal text-muted-foreground">6 digits</span>
                                </span>
                            }
                            value={form.data.pin}
                            onChange={(pin) => form.setData('pin', pin)}
                            onComplete={() => form.data.username && submit()}
                            error={Boolean(errors.pin)}
                            helper={
                                errors.pin && (
                                    <span className="flex items-center gap-1.5">
                                        <TriangleAlert className="size-3" aria-hidden />
                                        {errors.pin}
                                    </span>
                                )
                            }
                            disabled={form.processing}
                        />

                        <div className="mt-[3px] mb-px flex items-center justify-between">
                            <div className="flex items-center gap-2.5">
                                <Checkbox
                                    id="remember"
                                    checked={form.data.remember}
                                    onCheckedChange={(v) => form.setData('remember', v === true)}
                                    className="size-5 rounded-[6px]"
                                />
                                <Label htmlFor="remember" className="text-body font-normal">
                                    Remember this device
                                </Label>
                            </div>
                            <span className="text-body-sm font-semibold text-link">Forgot PIN?</span>
                        </div>

                        <Button
                            type="submit"
                            size="lg"
                            className="w-full disabled:opacity-100"
                            loading={form.processing}
                            disabled={form.data.pin.length !== 6}
                            data-test="login-button"
                        >
                            {form.processing ? 'Signing in...' : 'Sign In'}
                            {!form.processing && <ArrowRight />}
                        </Button>
                        <p className="text-center text-caption text-muted-foreground">
                            Forgot your PIN? Ask the outlet manager to reset it.
                        </p>
                    </form>
                </main>
            </div>
        </>
    );
}

/** Decorative maple leaf from the design kit (aria-hidden, never interactive). */
function MapleLeaf({ className }: { className: string }) {
    return (
        <svg viewBox="0 0 100 100" aria-hidden className={className + ' pointer-events-none'}>
            <defs>
                <linearGradient id="maple-leaf" x1="0" y1="0" x2="1" y2="1">
                    <stop offset="0" stopColor="#F0A040" />
                    <stop offset=".55" stopColor="#D4512B" />
                    <stop offset="1" stopColor="#932C15" />
                </linearGradient>
            </defs>
            <path fill="url(#maple-leaf)" d="M50 4 58 24 70 18 66 40 86 30 80 46 96 50 78 62 84 72 60 70 56 82 52 82 52 96 48 96 48 82 44 82 40 70 16 72 22 62 4 50 20 46 14 30 34 40 30 18 42 24Z" />
        </svg>
    );
}
