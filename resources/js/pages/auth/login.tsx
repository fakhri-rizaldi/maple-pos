import { Head, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Logo } from '@/components/maple/logo';
import { PinInput } from '@/components/maple/pin-input';
import { Alert } from '@/components/ui/alert';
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
            <div className="flex min-h-svh items-center justify-center bg-hero bg-[image:var(--gradient-hero-warm)] p-6 lg:grid lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)] lg:gap-4 lg:bg-background lg:p-4">
                <aside className="hidden h-full flex-col gap-6 rounded-[28px] bg-[image:var(--gradient-hero-warm)] p-10 lg:flex">
                    <Logo variant="full" />
                    <h2 className="mt-6 text-display text-foreground">
                        Good Food,
                        <br />
                        Good <span className="text-link">Mood!</span>
                    </h2>
                    <p className="max-w-sm text-body-lg text-muted-foreground">
                        Take orders, run the kitchen and close the till from one screen.
                    </p>
                    <img
                        src="/images/hero-food.png"
                        alt="A bowl of spiced rice with grilled chicken"
                        className="mt-auto w-full rounded-[20px] object-cover shadow-md"
                    />
                </aside>

                <main className="flex w-full max-w-[400px] flex-col gap-5 rounded-[28px] bg-card p-8 shadow-lg lg:max-w-none lg:items-center lg:bg-transparent lg:p-0 lg:shadow-none">
                    <form onSubmit={submit} className="flex w-full max-w-[400px] flex-col gap-5">
                        <Logo variant="full" className="self-center lg:hidden" />
                        <div className="flex flex-col gap-1.5">
                            <h1 className="text-h1 text-foreground">Welcome back</h1>
                            <p className="text-body text-muted-foreground">
                                Sign in to Maple POS with your username and 6-digit PIN.
                            </p>
                        </div>

                        {errors.pin && (
                            <Alert variant="destructive" data-test="login-error">
                                {errors.pin}
                            </Alert>
                        )}

                        <Input
                            label="Username"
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
                        />
                        <PinInput
                            label="PIN"
                            value={form.data.pin}
                            onChange={(pin) => form.setData('pin', pin)}
                            onComplete={() => form.data.username && submit()}
                            error={Boolean(errors.pin)}
                            disabled={form.processing}
                        />

                        <div className="flex items-center gap-2">
                            <Checkbox
                                id="remember"
                                checked={form.data.remember}
                                onCheckedChange={(v) => form.setData('remember', v === true)}
                            />
                            <Label htmlFor="remember">Remember this device</Label>
                        </div>

                        <Button
                            type="submit"
                            size="lg"
                            className="w-full"
                            loading={form.processing}
                            disabled={form.data.pin.length !== 6}
                            data-test="login-button"
                        >
                            {form.processing ? 'Signing in...' : 'Sign In'}
                        </Button>
                        <p className="text-center text-caption text-muted-foreground">
                            Forgot your PIN? Ask the Owner to reset it.
                        </p>
                    </form>
                </main>
            </div>
        </>
    );
}
