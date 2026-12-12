import * as SwitchPrimitive from "@radix-ui/react-switch"
import * as React from "react"

import { cn } from "@/lib/utils"

function Switch({
  size = "md",
  label,
  description,
  id,
  className,
  ...props
}: React.ComponentProps<typeof SwitchPrimitive.Root> & {
  size?: "sm" | "md"
  label?: React.ReactNode
  description?: React.ReactNode
}) {
  const auto = React.useId()
  const base = id ?? auto
  const control = (
    <SwitchPrimitive.Root
      id={base}
      data-slot="switch"
      className={cn(
        "peer inline-flex shrink-0 items-center rounded-full border border-transparent p-0.5 transition-colors outline-none hover:border-maple-300 focus-visible:ring-3 focus-visible:ring-ring/30 disabled:cursor-not-allowed disabled:opacity-50 disabled:hover:border-transparent data-[state=checked]:bg-primary data-[state=unchecked]:bg-input",
        size === "sm" ? "h-[18px] w-8" : "h-6 w-11",
        className
      )}
      {...props}
    >
      <SwitchPrimitive.Thumb
        className={cn(
          "pointer-events-none block rounded-full bg-primary-foreground shadow-e1 transition-transform data-[state=unchecked]:translate-x-0",
          size === "sm" ? "size-3 data-[state=checked]:translate-x-3.5" : "size-[18px] data-[state=checked]:translate-x-5"
        )}
      />
    </SwitchPrimitive.Root>
  )
  if (!label && !description) return control
  return (
    <div className="flex items-center justify-between gap-4">
      <div className="grid gap-0.5">
        {label && (
          <label htmlFor={base} className="text-body font-medium text-foreground select-none">
            {label}
          </label>
        )}
        {description && <p className="text-caption text-muted-foreground">{description}</p>}
      </div>
      {control}
    </div>
  )
}

export { Switch }
