import type { ReactNode } from "react";
import { Logo } from "@/components/maple/logo";

/** PIN cells share the card width (the default 48px cells stay for every other PinInput). */
export const stretchedPinCells =
    "[&_input]:min-w-0 [&_input]:flex-1 [&_input]:rounded-xl [&_input]:text-[30px]";

/** Signed-out page frame (login, choose PIN): flat-lay art behind a centred card with the logo. The art is decorative; only the file for the viewport loads. */
export function AuthFrame({ children }: { children: ReactNode }) {
    return (
        <div className="relative grid min-h-svh grid-cols-[minmax(0,1fr)] place-items-center overflow-hidden bg-hero bg-[image:var(--gradient-hero-warm)] px-4 py-[72px] md:p-6">
            <picture className="absolute inset-0">
                <source
                    media="(min-width: 768px)"
                    srcSet="/images/login/login-table-wide.svg"
                />
                <img
                    src="/images/login/login-table-phone.svg"
                    alt=""
                    className="pointer-events-none size-full object-cover object-center select-none"
                />
            </picture>
            <main className="relative flex w-full max-w-[464px] flex-col items-center gap-3 rounded-[28px] bg-card px-5 py-6 shadow-e4 md:gap-5 md:px-8 md:pt-9 md:pb-8">
                <Logo
                    variant="full"
                    className="[&_img]:h-[88px] md:[&_img]:h-[112px]"
                />
                {children}
            </main>
        </div>
    );
}
