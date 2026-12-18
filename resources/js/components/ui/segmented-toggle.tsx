import * as React from "react"

import { cn } from "@/lib/utils"

function SegmentedToggle<T extends string>({
  value,
  onValueChange,
  options,
  size = "md",
  "aria-label": label,
  className,
}: {
  value: T
  onValueChange: (v: T) => void
  options: { value: T; label: React.ReactNode }[]
  size?: "sm" | "md"
  "aria-label": string
  className?: string
}) {
  const refs = React.useRef<(HTMLButtonElement | null)[]>([])
  const index = Math.max(0, options.findIndex((o) => o.value === value))

  const onKeyDown = (e: React.KeyboardEvent) => {
    const step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[e.key]
    if (!step) return
    e.preventDefault()
    const next = (index + step + options.length) % options.length
    onValueChange(options[next].value)
    refs.current[next]?.focus()
  }

  return (
    <div
      role="radiogroup"
      aria-label={label}
      data-slot="segmented-toggle"
      onKeyDown={onKeyDown}
      className={cn("relative inline-flex rounded-full bg-secondary p-0.5", size === "sm" ? "h-7 text-body-sm" : "h-9 text-body", className)}
    >
      <div className="absolute inset-y-0.5 left-0.5 right-0.5 pointer-events-none">
        <span
          aria-hidden
          className="block h-full rounded-full bg-card shadow-e1 transition-transform duration-200 ease-out motion-reduce:transition-none"
          style={{ width: `${100 / options.length}%`, transform: `translateX(${index * 100}%)` }}
        />
      </div>
      {options.map((o, i) => (
        <button
          key={o.value}
          ref={(el) => {
            refs.current[i] = el
          }}
          type="button"
          role="radio"
          aria-checked={i === index}
          tabIndex={i === index ? 0 : -1}
          onClick={() => onValueChange(o.value)}
          className={cn(
            "relative z-10 flex-1 rounded-full px-3 transition-colors outline-none focus-visible:ring-3 focus-visible:ring-ring/30",
            i === index ? "text-foreground" : "text-muted-foreground"
          )}
        >
          {o.label}
        </button>
      ))}
    </div>
  )
}

export { SegmentedToggle }
