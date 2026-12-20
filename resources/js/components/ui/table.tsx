import * as React from "react"

import { cn } from "@/lib/utils"

/** Cells keep money and units on one line; when the columns do not fit, the wrapper scrolls sideways instead of the page. */
function Table({ className, ...props }: React.ComponentProps<"table">) {
  return (
    <div className="w-full overflow-x-auto max-xl:scroll-cue">
      <table data-slot="table" className={cn("w-full caption-bottom border-collapse text-body", className)} {...props} />
    </div>
  )
}

/** A fixed-layout table crushes its width-less column when the screen is narrower than the design: give that column a floor, so the table scrolls instead of overlapping. */
function minTableWidth(widths: (number | null | undefined)[], flexible: number): React.CSSProperties {
  return { minWidth: widths.reduce<number>((sum, w) => sum + (w ?? flexible), 0) }
}

function TableHeader(props: React.ComponentProps<"thead">) {
  return <thead data-slot="table-header" className="[&_tr]:h-10 [&_tr]:bg-muted [&_tr]:hover:bg-muted" {...props} />
}

function TableBody(props: React.ComponentProps<"tbody">) {
  return <tbody data-slot="table-body" {...props} />
}

/** Clicks on these inside a row keep their own action instead of opening the row. */
const ROW_IGNORE = "button, a, input, select, textarea, label, [role=switch], [role=checkbox], [role=menuitem], [data-row-ignore]"

function TableRow({
  className,
  selected,
  onOpen,
  onClick,
  onKeyDown,
  ...props
}: React.ComponentProps<"tr"> & { selected?: boolean; onOpen?: () => void }) {
  return (
    <tr
      data-slot="table-row"
      aria-selected={selected || undefined}
      tabIndex={onOpen ? 0 : undefined}
      onClick={(e) => {
        onClick?.(e)
        if (onOpen && e.currentTarget.contains(e.target as Node) && !(e.target as Element).closest(ROW_IGNORE)) onOpen() // portal clicks bubble through React, not the DOM
      }}
      onKeyDown={(e) => {
        onKeyDown?.(e)
        if (onOpen && e.key === "Enter" && e.target === e.currentTarget) {
          e.preventDefault() // else the Enter keypress lands on the button the opened sheet focuses
          onOpen()
        }
      }}
      className={cn(
        "h-14 border-t border-border text-foreground transition-colors first:border-t-0 hover:bg-muted [&>*]:px-3 [&>*:first-child]:pl-4 [&>*:last-child]:pr-4",
        onOpen && "cursor-pointer outline-none focus-visible:bg-secondary focus-visible:[&>*:first-child]:shadow-[inset_2px_0_0_var(--ring)]",
        selected && "bg-primary-soft [&>*:first-child]:shadow-[inset_2px_0_0_var(--primary)]",
        className
      )}
      {...props}
    />
  )
}

function TableHead({ className, ...props }: React.ComponentProps<"th">) {
  return <th data-slot="table-head" scope="col" className={cn("h-10 text-left text-overline font-medium whitespace-nowrap text-muted-foreground", className)} {...props} />
}

function TableCell({ className, ...props }: React.ComponentProps<"td">) {
  return <td data-slot="table-cell" className={cn("align-middle whitespace-nowrap", className)} {...props} />
}

export { minTableWidth, Table, TableHeader, TableBody, TableRow, TableHead, TableCell }
