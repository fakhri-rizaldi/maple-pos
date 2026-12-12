import * as React from "react"

import { cn } from "@/lib/utils"

export interface RadioOption {
  value: string
  label: React.ReactNode
  description?: React.ReactNode
  disabled?: boolean
}

/** Native radios (arrow keys and grouping for free), drawn as a 6px maple ring when on. */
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
  const auto = React.useId()
  const group = name ?? auto
  return (
    <div role="radiogroup" className={cn(orientation === "horizontal" ? "flex flex-wrap gap-5" : "grid gap-3", className)}>
      {options.map((option) => {
        const id = `${group}-${option.value}`
        return (
          <div key={option.value} className="flex items-start gap-2.5">
            <input
              type="radio"
              id={id}
              name={group}
              value={option.value}
              checked={value === undefined ? undefined : value === option.value}
              onChange={() => onValueChange?.(option.value)}
              disabled={option.disabled}
              className="peer size-5 shrink-0 appearance-none rounded-full border border-input bg-card outline-none transition-colors hover:border-maple-300 checked:border-[6px] checked:border-primary focus-visible:ring-3 focus-visible:ring-ring/30 disabled:cursor-not-allowed disabled:opacity-50"
            />
            <div className="grid gap-0.5 peer-disabled:opacity-50">
              <label htmlFor={id} className="text-body font-medium text-foreground select-none">
                {option.label}
              </label>
              {option.description && <p className="text-caption text-muted-foreground">{option.description}</p>}
            </div>
          </div>
        )
      })}
    </div>
  )
}

export { RadioGroup }
