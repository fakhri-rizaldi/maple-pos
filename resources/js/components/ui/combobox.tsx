import { ChevronDownIcon } from "@/components/icons"
import * as React from "react"

import { Input } from "@/components/ui/input"
import { cn } from "@/lib/utils"

type Option = { value: string; label: string }

/** Searchable select: trigger looks like SelectTrigger; the list is fixed under it (not portaled, so a sheet's focus trap keeps working). */
function Combobox({
  options,
  value,
  onValueChange,
  placeholder,
  searchPlaceholder = "Search",
  emptyText = "No results found",
  className,
  disabled,
  ...props
}: {
  options: Option[]
  value: string
  onValueChange: (value: string) => void
  placeholder: string
  searchPlaceholder?: string
  emptyText?: string
} & Omit<React.ComponentProps<"button">, "value" | "onChange">) {
  const [open, setOpen] = React.useState(false)
  const [query, setQuery] = React.useState("")
  const [active, setActive] = React.useState(0)
  const [rect, setRect] = React.useState<DOMRect | null>(null)
  const root = React.useRef<HTMLDivElement>(null)
  const list = React.useRef<HTMLUListElement>(null)
  const trigger = React.useRef<HTMLButtonElement>(null)

  const q = query.trim().toLowerCase()
  const shown = options.filter((o) => o.label.toLowerCase().includes(q))
  const selected = options.find((o) => o.value === value)

  const close = React.useCallback((refocus = false) => {
    setOpen(false)
    setQuery("")
    if (refocus) trigger.current?.focus()
  }, [])
  const pick = (o: Option) => {
    onValueChange(o.value)
    close(true)
  }

  React.useEffect(() => {
    if (!open) return
    const outside = (e: PointerEvent) => !root.current?.contains(e.target as Node) && close()
    const onScroll = (e: Event) => !list.current?.contains(e.target as Node) && close()
    // Window capture runs before Radix's document-level Escape handler, so the surrounding sheet stays open.
    const esc = (e: KeyboardEvent) => {
      if (e.key !== "Escape") return
      e.stopPropagation()
      close(true)
    }
    window.addEventListener("keydown", esc, true)
    document.addEventListener("pointerdown", outside)
    window.addEventListener("scroll", onScroll, true)
    const onResize = () => close()
    window.addEventListener("resize", onResize)
    return () => {
      window.removeEventListener("keydown", esc, true)
      document.removeEventListener("pointerdown", outside)
      window.removeEventListener("scroll", onScroll, true)
      window.removeEventListener("resize", onResize)
    }
  }, [open, close])

  React.useEffect(() => {
    list.current?.children[active]?.scrollIntoView({ block: "nearest" })
  }, [active, open])

  const keys = (e: React.KeyboardEvent) => {
    if (e.key === "ArrowDown" || e.key === "ArrowUp") {
      e.preventDefault()
      setActive((a) => Math.max(0, Math.min(shown.length - 1, a + (e.key === "ArrowDown" ? 1 : -1))))
    } else if (e.key === "Enter") {
      e.preventDefault()
      if (shown[active]) pick(shown[active])
    }
  }

  return (
    <div ref={root} data-slot="combobox" className="relative">
      <button
        ref={trigger}
        type="button"
        role="combobox"
        aria-expanded={open}
        aria-haspopup="listbox"
        disabled={disabled}
        data-state={open ? "open" : "closed"}
        data-placeholder={selected ? undefined : ""}
        onClick={() => {
          setRect(trigger.current!.getBoundingClientRect())
          setActive(Math.max(0, options.findIndex((o) => o.value === value)))
          setOpen(true)
        }}
        className={cn(
          "group/trigger flex h-[38px] max-md:min-h-10 w-full items-center justify-between gap-1.5 rounded-md border border-border bg-card py-0 pr-3 pl-3.5 text-body font-medium text-foreground whitespace-nowrap transition-colors outline-none hover:bg-secondary focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/30 aria-invalid:border-destructive data-[state=open]:border-ring data-[state=open]:ring-3 data-[state=open]:ring-ring/30 data-[placeholder]:text-muted-foreground disabled:cursor-not-allowed disabled:opacity-50 [&_svg]:pointer-events-none [&_svg]:shrink-0",
          className
        )}
        {...props}
      >
        <span className="line-clamp-1">{selected?.label ?? placeholder}</span>
        <ChevronDownIcon className="size-3.5 text-foreground group-data-[state=open]/trigger:rotate-180" />
      </button>
      {open && rect && (
        <div
          style={{ position: "fixed", top: rect.bottom + 4, left: rect.left, minWidth: Math.max(rect.width, 192) }}
          className="z-50 flex flex-col gap-1.5 rounded-md bg-popover p-1.5 text-popover-foreground shadow-e2 ring-1 ring-border"
        >
          <Input
            autoFocus
            aria-label={searchPlaceholder}
            placeholder={searchPlaceholder}
            value={query}
            className="max-md:h-10"
            onChange={(e) => {
              setQuery(e.target.value)
              setActive(0)
            }}
            onKeyDown={keys}
          />
          <ul ref={list} role="listbox" className="max-h-60 overflow-y-auto">
            {shown.map((o, i) => (
              <li
                key={o.value}
                role="option"
                aria-selected={o.value === value}
                data-active={i === active || undefined}
                onPointerMove={() => setActive(i)}
                onClick={() => pick(o)}
                className="flex min-h-8 cursor-pointer items-center rounded-sm px-2.5 py-1.5 text-body data-[active]:bg-secondary max-md:min-h-10"
              >
                {o.label}
              </li>
            ))}
            {shown.length === 0 && <li className="px-2.5 py-2 text-caption text-muted-foreground">{emptyText}</li>}
          </ul>
        </div>
      )}
    </div>
  )
}

export { Combobox }
