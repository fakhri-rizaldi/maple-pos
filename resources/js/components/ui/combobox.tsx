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
  contained = false,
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
  /** Position the list under the trigger inside its parent instead of fixed to the viewport: needed in a dialog, whose transform makes "fixed" relative to the dialog and clips it. */
  contained?: boolean
} & Omit<React.ComponentProps<"button">, "value" | "onChange">) {
  const [open, setOpen] = React.useState(false)
  const [query, setQuery] = React.useState("")
  const [active, setActive] = React.useState(0)
  const [rect, setRect] = React.useState<DOMRect | null>(null)
  const root = React.useRef<HTMLDivElement>(null)
  const list = React.useRef<HTMLUListElement>(null)
  const trigger = React.useRef<HTMLButtonElement>(null)
  const openWidth = React.useRef(0)
  const uid = React.useId()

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
    // The Android keyboard resizes the height only, so close on a width change and otherwise re-measure.
    const onResize = () => (window.innerWidth !== openWidth.current ? close() : setRect(trigger.current!.getBoundingClientRect()))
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

  const width = Math.max(rect?.width ?? 0, 192)
  const left = rect ? Math.max(8, Math.min(rect.left, window.innerWidth - 8 - width)) : 0
  const below = rect ? window.innerHeight - rect.bottom : 0
  const up = !contained && !!rect && below < 320 && rect.top > below
  const place = contained ? (up ? { position: "absolute" as const, bottom: "100%", marginBottom: 4, left: 0 } : { position: "absolute" as const, top: "100%", marginTop: 4, left: 0 }) : rect ? (up ? { bottom: window.innerHeight - rect.top + 4 } : { top: rect.bottom + 4 }) : {}
  const listMax = Math.max(80, Math.min(240, (up ? rect!.top : below) - 4 - 56))

  return (
    <div
      ref={root}
      data-slot="combobox"
      className="relative"
      onBlur={(e) => open && e.relatedTarget && !root.current?.contains(e.relatedTarget as Node) && close()}
    >
      <button
        ref={trigger}
        type="button"
        role="combobox"
        aria-expanded={open}
        aria-haspopup="listbox"
        aria-controls={open ? `${uid}-list` : undefined}
        disabled={disabled}
        data-state={open ? "open" : "closed"}
        data-placeholder={selected ? undefined : ""}
        onKeyDown={(e) => {
          if (e.key === "ArrowDown" && !open) {
            e.preventDefault()
            trigger.current!.click()
          }
        }}
        onClick={() => {
          if (open) return close()
          openWidth.current = window.innerWidth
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
          style={contained ? { ...place, minWidth: "100%" } : { position: "fixed", ...place, left, minWidth: width }}
          className="z-50 flex flex-col gap-1.5 rounded-md bg-popover p-1.5 text-popover-foreground shadow-e2 ring-1 ring-border"
        >
          <Input
            autoFocus
            role="searchbox"
            aria-controls={`${uid}-list`}
            aria-activedescendant={shown[active] ? `${uid}-${active}` : undefined}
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
          <ul onMouseDown={(e) => e.preventDefault()} /* keep focus in the search box, so clicking an option is not a blur */ ref={list} id={`${uid}-list`} role="listbox" aria-label={props["aria-label"] ?? placeholder} style={{ maxHeight: listMax }} className="overflow-y-auto">
            {shown.map((o, i) => (
              <li
                key={o.value}
                id={`${uid}-${i}`}
                role="option"
                aria-selected={o.value === value}
                data-active={i === active || undefined}
                onPointerMove={() => setActive(i)}
                onClick={() => pick(o)}
                className="flex min-h-8 cursor-pointer items-center rounded-sm px-2.5 py-1.5 text-body data-[active]:bg-secondary max-xl:min-h-10"
              >
                {o.label}
              </li>
            ))}
            {shown.length === 0 && <li role="presentation" className="px-2.5 py-2 text-caption text-muted-foreground">{emptyText}</li>}
          </ul>
        </div>
      )}
    </div>
  )
}

export { Combobox }
