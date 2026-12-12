import * as React from "react"

import { Field, fieldClass } from "@/components/ui/field"
import { cn } from "@/lib/utils"

function Textarea({
  className,
  id,
  label,
  helper,
  error,
  ...props
}: React.ComponentProps<"textarea"> & { label?: React.ReactNode; helper?: React.ReactNode; error?: string | boolean }) {
  const auto = React.useId()
  const base = id ?? auto
  return (
    <Field id={base} label={label} helper={helper} error={error}>
      <textarea
        id={base}
        data-slot="textarea"
        aria-invalid={error ? true : undefined}
        aria-describedby={helper || typeof error === "string" ? `${base}-helper` : undefined}
        className={cn(fieldClass, "min-h-24 resize-y px-3.5 py-2.5 text-body", className)}
        {...props}
      />
    </Field>
  )
}

export { Textarea }
