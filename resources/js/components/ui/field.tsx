import * as React from "react"

import { cn } from "@/lib/utils"

/** Label, helper and error around a control; shared by Input, Textarea and Select. */
export function Field({
  id,
  label,
  helper,
  error,
  children,
  className,
}: {
  id: string
  label?: React.ReactNode
  helper?: React.ReactNode
  error?: string | boolean
  children: React.ReactNode
  className?: string
}) {
  const message = typeof error === "string" ? error : helper
  return (
    <div className={cn("flex w-full flex-col gap-1.5 has-disabled:opacity-50 has-disabled:[&_:disabled]:opacity-100", className)}>
      {label && (
        <label htmlFor={id} className="text-body-strong text-foreground">
          {label}
        </label>
      )}
      {children}
      {message && (
        <span id={`${id}-helper`} className={cn("text-caption", error ? "text-destructive" : "text-muted-foreground")}>
          {message}
        </span>
      )}
    </div>
  )
}

export const fieldClass =
  "w-full min-w-0 rounded-md border border-input bg-card font-sans text-foreground transition-colors outline-none placeholder:text-muted-foreground hover:border-neutral-300 focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/30 disabled:pointer-events-none disabled:opacity-50 aria-invalid:border-destructive aria-invalid:focus-visible:ring-destructive/30 dark:hover:border-neutral-600"
