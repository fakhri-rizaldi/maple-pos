import { cva, type VariantProps } from "class-variance-authority"
import * as React from "react"

import { cn } from "@/lib/utils"

const cardVariants = cva("flex flex-col gap-2 rounded-xl", {
  variants: {
    variant: {
      default: "bg-card text-card-foreground shadow-e1",
      outline: "border border-border bg-card text-card-foreground",
      elevated: "bg-card text-card-foreground shadow-e2",
      brand: "bg-primary text-primary-foreground shadow-glow",
      inverse: "bg-inverse text-inverse-foreground",
    },
    padding: { md: "p-4", lg: "p-6" },
  },
  defaultVariants: { variant: "default", padding: "md" },
})

/** Surface for grouped content; `brand` and `inverse` carry their own foreground colour. */
function Card({ className, variant, padding, ...props }: React.ComponentProps<"div"> & VariantProps<typeof cardVariants>) {
  return <div data-slot="card" className={cn(cardVariants({ variant, padding }), className)} {...props} />
}

export { Card, cardVariants }
