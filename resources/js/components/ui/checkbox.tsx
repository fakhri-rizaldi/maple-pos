import * as CheckboxPrimitive from "@radix-ui/react-checkbox"
import { CheckIcon, MinusIcon } from "@/components/icons"
import * as React from "react"

import { cn } from "@/lib/utils"

function Checkbox({
  className,
  id,
  label,
  description,
  ...props
}: React.ComponentProps<typeof CheckboxPrimitive.Root> & { label?: React.ReactNode; description?: React.ReactNode }) {
  const auto = React.useId()
  const base = id ?? auto
  const box = (
    <CheckboxPrimitive.Root
      id={base}
      data-slot="checkbox"
      className={cn(
        "peer inline-flex size-5 shrink-0 items-center justify-center rounded-xs border-[1.5px] border-input bg-card text-primary-foreground transition-colors outline-none hover:border-maple-300 focus-visible:ring-3 focus-visible:ring-ring/30 disabled:cursor-not-allowed disabled:opacity-50 disabled:hover:border-input data-[state=checked]:border-primary data-[state=checked]:bg-primary data-[state=checked]:hover:border-primary-hover data-[state=checked]:hover:bg-primary-hover data-[state=indeterminate]:border-primary data-[state=indeterminate]:bg-primary data-[state=indeterminate]:hover:border-primary-hover data-[state=indeterminate]:hover:bg-primary-hover aria-invalid:border-destructive [&_svg]:size-3.5 [&_svg]:stroke-[2.6]",
        className
      )}
      {...props}
    >
      <CheckboxPrimitive.Indicator className="group grid place-content-center">
        <MinusIcon className="hidden group-data-[state=indeterminate]:block" aria-hidden="true" />
        <CheckIcon className="hidden group-data-[state=checked]:block" />
      </CheckboxPrimitive.Indicator>
    </CheckboxPrimitive.Root>
  )
  if (!label && !description) return box
  return (
    <div className="flex items-start gap-2.5">
      {box}
      <div className="grid gap-0.5 peer-disabled:opacity-50">
        {label && (
          <label htmlFor={base} className="text-body text-foreground select-none">
            {label}
          </label>
        )}
        {description && <p className="text-caption text-muted-foreground">{description}</p>}
      </div>
    </div>
  )
}

export { Checkbox }
