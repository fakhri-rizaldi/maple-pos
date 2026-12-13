import * as RadioGroupPrimitive from "@radix-ui/react-radio-group"
import * as React from "react"

import { cn } from "@/lib/utils"

export interface RadioOption {
  value: string
  label: React.ReactNode
  description?: React.ReactNode
  disabled?: boolean
}

/** 20px circle; on = 6px maple ring. */
function RadioGroup({
  options,
  value,
  onValueChange,
  name,
  orientation = "vertical",
  className,
}: {
  options: RadioOption[]
  value?: string
  onValueChange?: (value: string) => void
  name?: string
  orientation?: "vertical" | "horizontal"
  className?: string
}) {
  const group = React.useId()
  return (
    <RadioGroupPrimitive.Root
      value={value}
      onValueChange={onValueChange}
      name={name}
      orientation={orientation}
      className={cn(orientation === "horizontal" ? "flex flex-wrap gap-5" : "grid gap-3", className)}
    >
      {options.map((option) => {
        const id = `${group}-${option.value}`
        return (
          <div key={option.value} className="flex items-start gap-2.5">
            <RadioGroupPrimitive.Item
              id={id}
              value={option.value}
              disabled={option.disabled}
              className="peer size-5 shrink-0 rounded-full border-[1.5px] border-input bg-card outline-none transition-colors hover:border-maple-300 focus-visible:ring-3 focus-visible:ring-ring/30 disabled:cursor-not-allowed disabled:opacity-50 data-[state=checked]:border-[6px] data-[state=checked]:border-primary data-[state=checked]:hover:border-primary-hover"
            />
            <div className="grid gap-0.5 peer-disabled:opacity-50">
              <label htmlFor={id} className="text-body text-foreground select-none">
                {option.label}
              </label>
              {option.description && <p className="text-caption text-muted-foreground">{option.description}</p>}
            </div>
          </div>
        )
      })}
    </RadioGroupPrimitive.Root>
  )
}

export { RadioGroup }
