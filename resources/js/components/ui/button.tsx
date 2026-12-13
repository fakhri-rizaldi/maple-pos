import { Slot } from "@radix-ui/react-slot"
import { cva, type VariantProps } from "class-variance-authority"
import { LoaderIcon } from "@/components/icons"
import * as React from "react"

import { cn } from "@/lib/utils"

const buttonVariants = cva(
  "inline-flex shrink-0 items-center justify-center rounded-full font-sans text-button whitespace-nowrap transition-colors outline-none select-none focus-visible:ring-3 focus-visible:ring-ring/30 disabled:pointer-events-none disabled:opacity-50 aria-busy:pointer-events-none [&_svg]:pointer-events-none [&_svg]:shrink-0",
  {
    variants: {
      variant: {
        primary: "bg-primary text-primary-foreground shadow-glow hover:bg-primary-hover active:bg-maple-800",
        secondary: "bg-secondary text-secondary-foreground hover:bg-accent hover:text-accent-foreground active:bg-maple-200 dark:active:bg-maple-900",
        outline: "border border-border bg-card text-foreground hover:bg-accent hover:text-accent-foreground active:bg-maple-200 dark:active:bg-maple-900",
        ghost: "text-foreground hover:bg-accent hover:text-accent-foreground active:bg-maple-200 dark:active:bg-maple-900",
        destructive: "bg-destructive text-primary-foreground hover:bg-error-600 active:bg-error-700",
        link: "h-auto px-0 text-link underline-offset-4 hover:underline active:text-maple-800 dark:active:text-maple-200",
      },
      size: {
        sm: "h-[26px] gap-1 px-3 text-body-sm font-semibold [&_svg]:size-3",
        md: "h-[38px] gap-2 px-6 [&_svg]:size-[15px]",
        lg: "h-11 gap-2 px-6 text-body-strong font-semibold [&_svg]:size-4",
        // Starter layouts (sidebar trigger, mobile menu) use a bare icon button.
        icon: "size-9 [&_svg]:size-5",
      },
    },
    defaultVariants: { variant: "primary", size: "md" },
  }
)

function Button({
  className,
  variant,
  size,
  loading = false,
  asChild = false,
  disabled,
  children,
  ...props
}: React.ComponentProps<"button"> &
  VariantProps<typeof buttonVariants> & { asChild?: boolean; loading?: boolean }) {
  const Comp = asChild ? Slot : "button"
  return (
    <Comp
      data-slot="button"
      aria-busy={loading || undefined}
      disabled={asChild ? undefined : disabled || loading}
      className={cn(buttonVariants({ variant, size }), className)}
      {...props}
    >
      {asChild ? (
        children
      ) : (
        <>
          {loading && <LoaderIcon className="animate-spin motion-reduce:animate-none" aria-hidden="true" />}
          {children}
        </>
      )}
    </Comp>
  )
}

export { Button, buttonVariants }
