import { ChevronLeftIcon, ChevronRightIcon } from "@/components/icons"
import * as React from "react"

import { cn } from "@/lib/utils"

const item =
  "inline-flex size-8 items-center justify-center rounded-full border text-body-sm font-semibold tabular-nums transition-colors outline-none focus-visible:ring-3 focus-visible:ring-ring/30 disabled:pointer-events-none disabled:opacity-50 [&_svg]:size-3.5"
const idle = "border-border bg-card text-foreground hover:border-transparent hover:bg-accent"
const current = "border-primary bg-primary text-primary-foreground"

/** One 32px page control: a page number, a chevron or (with `ellipsis`) the gap marker. */
function PageItem({ active, ellipsis, className, ...props }: React.ComponentProps<"button"> & { active?: boolean; ellipsis?: boolean }) {
  const classes = cn(item, ellipsis ? "border-transparent text-muted-foreground hover:bg-accent" : active ? current : idle, className)
  return ellipsis ? <span aria-hidden="true" className={classes} {...props as React.ComponentProps<"span">} /> : <button type="button" className={classes} {...props} />
}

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
  return (
    <nav aria-label="Pagination" className={cn("flex items-center gap-1.5", className)}>
      <PageItem aria-label="Previous page" disabled={page <= 1} onClick={() => onPageChange(page - 1)}>
        <ChevronLeftIcon />
      </PageItem>
      {pageList(page, pageCount, siblingCount).map((p, i) =>
        p === "ellipsis" ? (
          <PageItem key={`e${i}`} ellipsis>
            …
          </PageItem>
        ) : (
          <PageItem key={p} aria-label={`Page ${p}`} aria-current={p === page ? "page" : undefined} active={p === page} onClick={() => onPageChange(p)}>
            {p}
          </PageItem>
        )
      )}
      <PageItem aria-label="Next page" disabled={page >= pageCount} onClick={() => onPageChange(page + 1)}>
        <ChevronRightIcon />
      </PageItem>
    </nav>
  )
}

export { PageItem, Pagination }
