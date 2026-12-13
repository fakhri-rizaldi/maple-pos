import { ChevronLeftIcon, ChevronRightIcon, MoreIcon } from "@/components/icons"
import * as React from "react"

import { cn } from "@/lib/utils"

const item =
  "inline-flex size-8 items-center justify-center rounded-full border text-body-sm font-medium tabular-nums transition-colors outline-none focus-visible:ring-3 focus-visible:ring-ring/30 disabled:pointer-events-none disabled:opacity-50 [&_svg]:size-4"

function pageList(page: number, count: number, sibling: number): (number | "ellipsis")[] {
  if (count <= sibling * 2 + 5) return Array.from({ length: count }, (_, i) => i + 1)
  const left = Math.max(page - sibling, 2)
  const right = Math.min(page + sibling, count - 1)
  const pages: (number | "ellipsis")[] = [1]
  if (left > 2) pages.push("ellipsis")
  for (let p = left; p <= right; p++) pages.push(p)
  if (right < count - 1) pages.push("ellipsis")
  pages.push(count)
  return pages
}

function Pagination({
  page,
  pageCount,
  onPageChange,
  siblingCount = 1,
  className,
}: {
  page: number
  pageCount: number
  onPageChange: (page: number) => void
  siblingCount?: number
  className?: string
}) {
  const idle = "border-border bg-card text-foreground hover:bg-accent hover:text-accent-foreground"
  return (
    <nav aria-label="Pagination" className={cn("flex items-center gap-1.5", className)}>
      <button type="button" aria-label="Previous page" disabled={page <= 1} onClick={() => onPageChange(page - 1)} className={cn(item, idle)}>
        <ChevronLeftIcon />
      </button>
      {pageList(page, pageCount, siblingCount).map((p, i) =>
        p === "ellipsis" ? (
          <span key={`e${i}`} aria-hidden="true" className={cn(item, "border-transparent text-muted-foreground")}>
            <MoreIcon />
          </span>
        ) : (
          <button
            key={p}
            type="button"
            aria-label={`Page ${p}`}
            aria-current={p === page ? "page" : undefined}
            onClick={() => onPageChange(p)}
            className={cn(item, p === page ? "border-primary bg-primary text-primary-foreground" : idle)}
          >
            {p}
          </button>
        )
      )}
      <button type="button" aria-label="Next page" disabled={page >= pageCount} onClick={() => onPageChange(page + 1)} className={cn(item, idle)}>
        <ChevronRightIcon />
      </button>
    </nav>
  )
}

export { Pagination }
