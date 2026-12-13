import { cva, type VariantProps } from "class-variance-authority"
import * as React from "react"

import { cn } from "@/lib/utils"

const badgeVariants = cva(
  "inline-flex shrink-0 items-center justify-center gap-1 rounded-full whitespace-nowrap [&_svg]:size-3",
  {
    variants: {
      tone: { neutral: "", primary: "", success: "", warning: "", danger: "", info: "" },
      appearance: {
        soft: "",
        solid: "text-primary-foreground",
        outline: "border bg-card",
      },
      size: {
        sm: "h-[22px] px-2.5 text-caption font-medium",
        md: "h-6 px-3 text-body-sm font-semibold",
      },
    },
    compoundVariants: [
      { appearance: "soft", tone: "neutral", class: "bg-secondary text-subtle-foreground" },
      { appearance: "soft", tone: "primary", class: "bg-primary-soft text-link" },
      { appearance: "soft", tone: "success", class: "bg-success-soft text-success" },
      { appearance: "soft", tone: "warning", class: "bg-warning-soft text-warning" },
      { appearance: "soft", tone: "danger", class: "bg-error-100 text-error-700" },
      { appearance: "soft", tone: "info", class: "bg-info-soft text-info" },
      { appearance: "solid", tone: "neutral", class: "bg-inverse text-inverse-foreground" },
      { appearance: "solid", tone: "primary", class: "bg-primary" },
      { appearance: "solid", tone: "success", class: "bg-success dark:text-background" },
      { appearance: "solid", tone: "warning", class: "bg-warning-400 text-foreground dark:text-background" },
      { appearance: "solid", tone: "danger", class: "bg-destructive dark:text-background" },
      { appearance: "solid", tone: "info", class: "bg-info" },
      { appearance: "outline", tone: "neutral", class: "border-inverse text-subtle-foreground" },
      { appearance: "outline", tone: "primary", class: "border-primary text-link" },
      { appearance: "outline", tone: "success", class: "border-success text-success" },
      { appearance: "outline", tone: "warning", class: "border-warning-400 text-warning" },
      { appearance: "outline", tone: "danger", class: "border-destructive text-error-700" },
      { appearance: "outline", tone: "info", class: "border-info text-info" },
    ],
    defaultVariants: { tone: "neutral", appearance: "soft", size: "sm" },
  }
)

function Badge({
  className,
  tone,
  appearance,
  size,
  ...props
}: React.ComponentProps<"span"> & VariantProps<typeof badgeVariants>) {
  return <span data-slot="badge" className={cn(badgeVariants({ tone, appearance, size }), className)} {...props} />
}

export { Badge, badgeVariants }
