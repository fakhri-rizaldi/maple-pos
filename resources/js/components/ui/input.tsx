import * as React from "react"

import { Field, fieldClass } from "@/components/ui/field"
import { cn } from "@/lib/utils"

function Input({
  className,
  id,
  label,
  helper,
  error,
  ...props
}: React.ComponentProps<"input"> & { label?: React.ReactNode; helper?: React.ReactNode; error?: string | boolean }) {
  const auto = React.useId()
  const base = id ?? auto
  const hasHelper = Boolean(helper || typeof error === "string")
  const input = (
    <input
      id={base}
      data-slot="input"
      aria-invalid={error ? true : undefined}
      aria-describedby={hasHelper ? `${base}-helper` : undefined}
      className={cn(fieldClass, "h-[38px] px-3.5 text-body", className)}
      {...props}
    />
  )
  // Bare input when there is nothing to wrap, so starter forms (own Label) are unchanged.
  return label || hasHelper ? (
    <Field id={base} label={label} helper={helper} error={error}>
      {input}
    </Field>
  ) : (
    input
  )
}

export { Input }
