import * as React from "react"

import { Field, fieldClass } from "@/components/ui/field"
import { cn } from "@/lib/utils"

function Input({
  className,
  id,
  label,
  helper,
  error,
  size = "md",
  leading,
  trailing,
  ...props
}: Omit<React.ComponentProps<"input">, "size"> & {
  label?: React.ReactNode
  helper?: React.ReactNode
  error?: string | boolean
  size?: "sm" | "md" | "lg"
  /** Icon inside the field, before the text. */
  leading?: React.ReactNode
  /** Icon or button inside the field, after the text. */
  trailing?: React.ReactNode
}) {
  const auto = React.useId()
  const base = id ?? auto
  const hasHelper = Boolean(helper || typeof error === "string")
  const input = (
    <input
      id={base}
      data-slot="input"
      aria-invalid={error ? true : undefined}
      aria-describedby={hasHelper ? `${base}-helper` : undefined}
      className={cn(fieldClass, size === "sm" ? "h-8 text-body-sm" : size === "lg" ? "h-11 text-body" : "h-[38px] text-body", leading ? "pl-9" : "pl-3", trailing ? "pr-9" : "pr-3", className)}
      {...props}
    />
  )
  const field =
    leading || trailing ? (
      <div className="relative">
        {leading && <span className="pointer-events-none absolute top-1/2 left-3 flex -translate-y-1/2 text-muted-foreground [&_svg]:size-4">{leading}</span>}
        {input}
        {trailing && <span className="absolute top-1/2 right-3 flex -translate-y-1/2 text-muted-foreground [&_svg]:size-3.5">{trailing}</span>}
      </div>
    ) : (
      input
    )
  // Bare input when there is nothing to wrap, so starter forms (own Label) are unchanged.
  return label || hasHelper ? (
    <Field id={base} label={label} helper={helper} error={error}>
      {field}
    </Field>
  ) : (
    field
  )
}

export { Input }
