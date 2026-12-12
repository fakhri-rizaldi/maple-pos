import { cva, type VariantProps } from "class-variance-authority"
import * as React from "react"

import { cn } from "@/lib/utils"

const badgeVariants = cva(
  "inline-flex h-[22px] shrink-0 items-center justify-center gap-1 rounded-full px-2.5 text-caption font-medium whitespace-nowrap [&_svg]:size-3",
  {
    variants: {
      tone: { neutral: "", primary: "", success: "", warning: "", danger: "", info: "" },
      appearance: {
        soft: "",
        solid: "text-primary-foreground",
        outline: "border border-current bg-card",
      },
    },
    compoundVariants: [
      { appearance: "soft", tone: "neutral", class: "bg-secondary text-secondary-foreground" },
      { appearance: "soft", tone: "primary", class: "bg-primary-soft text-link" },
      { appearance: "soft", tone: "success", class: "bg-success-soft text-success" },
      { appearance: "soft", tone: "warning", class: "bg-warning-soft text-warning" },
      { appearance: "soft", tone: "danger", class: "bg-destructive/10 text-destructive" },
      { appearance: "soft", tone: "info", class: "bg-info-soft text-info" },
      { appearance: "solid", tone: "neutral", class: "bg-inverse text-inverse-foreground" },
      { appearance: "solid", tone: "primary", class: "bg-primary" },
      { appearance: "solid", tone: "success", class: "bg-success-700" },
      { appearance: "solid", tone: "warning", class: "bg-warning-700" },
      { appearance: "solid", tone: "danger", class: "bg-error-500" },
      { appearance: "solid", tone: "info", class: "bg-info-700" },
      { appearance: "outline", tone: "neutral", class: "text-foreground" },
      { appearance: "outline", tone: "primary", class: "text-link" },
      { appearance: "outline", tone: "success", class: "text-success" },
      { appearance: "outline", tone: "warning", class: "text-warning" },
      { appearance: "outline", tone: "danger", class: "text-destructive" },
      { appearance: "outline", tone: "info", class: "text-info" },
    ],
    defaultVariants: { tone: "neutral", appearance: "soft" },
  }
)

function Badge({
  className,
  tone,
  appearance,
  ...props
}: React.ComponentProps<"span"> & VariantProps<typeof badgeVariants>) {
  return <span data-slot="badge" className={cn(badgeVariants({ tone, appearance }), className)} {...props} />
}

export { Badge, badgeVariants }
