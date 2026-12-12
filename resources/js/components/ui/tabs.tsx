import * as TabsPrimitive from "@radix-ui/react-tabs"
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
        segmented: "h-8 rounded-full px-4 hover:bg-accent hover:text-accent-foreground data-[state=active]:bg-card data-[state=active]:text-foreground data-[state=active]:shadow-e1",
        underline: "-mb-px h-10 border-b-2 border-transparent px-1 hover:text-foreground data-[state=active]:border-primary data-[state=active]:text-foreground",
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
  return (
    <TabsPrimitive.Root
      value={value}
      defaultValue={value === undefined ? (defaultValue ?? items[0]?.value) : undefined}
      onValueChange={onValueChange}
      className={cn("flex flex-col gap-4", className)}
    >
      <TabsPrimitive.List aria-label={label} className={listVariants({ variant })}>
        {items.map((item) => (
          <TabsPrimitive.Trigger key={item.value} value={item.value} disabled={item.disabled} className={triggerVariants({ variant })}>
            {item.label}
          </TabsPrimitive.Trigger>
        ))}
      </TabsPrimitive.List>
      {items.map(
        (item) =>
          item.content !== undefined && (
            <TabsPrimitive.Content key={item.value} value={item.value} className="outline-none">
              {item.content}
            </TabsPrimitive.Content>
          )
      )}
    </TabsPrimitive.Root>
  )
}

export { Tabs }
