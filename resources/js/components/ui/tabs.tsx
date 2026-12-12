import { cva } from "class-variance-authority"
import * as React from "react"

import { cn } from "@/lib/utils"

const listVariants = cva("inline-flex w-fit items-center", {
  variants: {
    variant: {
      segmented: "gap-1 rounded-full bg-secondary p-1",
      underline: "gap-5 border-b border-border",
    },
  },
})

const triggerVariants = cva(
  "inline-flex items-center justify-center gap-1.5 text-button whitespace-nowrap text-muted-foreground transition-colors outline-none focus-visible:ring-3 focus-visible:ring-ring/30 disabled:pointer-events-none disabled:opacity-50",
  {
    variants: {
      variant: {
        segmented: "h-8 rounded-full px-4 hover:bg-accent hover:text-accent-foreground aria-selected:bg-card aria-selected:text-foreground aria-selected:shadow-e1",
        underline: "-mb-px h-10 border-b-2 border-transparent px-1 hover:text-foreground aria-selected:border-primary aria-selected:text-foreground",
      },
    },
  }
)

export interface TabItem {
  value: string
  label: React.ReactNode
  content?: React.ReactNode
  disabled?: boolean
}

function Tabs({
  items,
  value,
  defaultValue,
  onValueChange,
  variant = "segmented",
  label,
  className,
}: {
  items: TabItem[]
  value?: string
  defaultValue?: string
  onValueChange?: (value: string) => void
  variant?: "segmented" | "underline"
  label?: string
  className?: string
}) {
  const id = React.useId()
  const [inner, setInner] = React.useState(defaultValue ?? items[0]?.value)
  const current = value ?? inner
  const select = (next: string) => {
    setInner(next)
    onValueChange?.(next)
  }
  const onKeyDown = (event: React.KeyboardEvent) => {
    const step = event.key === "ArrowRight" ? 1 : event.key === "ArrowLeft" ? -1 : 0
    if (!step) return
    const enabled = items.filter((item) => !item.disabled)
    const next = enabled[(enabled.findIndex((item) => item.value === current) + step + enabled.length) % enabled.length]
    select(next.value)
    document.getElementById(`${id}-tab-${next.value}`)?.focus()
    event.preventDefault()
  }
  const panel = items.find((item) => item.value === current)
  return (
    <div className={cn("flex flex-col gap-4", className)}>
      <div role="tablist" aria-label={label} onKeyDown={onKeyDown} className={listVariants({ variant })}>
        {items.map((item) => (
          <button
            key={item.value}
            type="button"
            role="tab"
            id={`${id}-tab-${item.value}`}
            aria-selected={item.value === current}
            aria-controls={`${id}-panel`}
            tabIndex={item.value === current ? 0 : -1}
            disabled={item.disabled}
            onClick={() => select(item.value)}
            className={triggerVariants({ variant })}
          >
            {item.label}
          </button>
        ))}
      </div>
      {panel?.content !== undefined && (
        <div role="tabpanel" id={`${id}-panel`} aria-labelledby={`${id}-tab-${current}`} className="outline-none">
          {panel.content}
        </div>
      )}
    </div>
  )
}

export { Tabs }
