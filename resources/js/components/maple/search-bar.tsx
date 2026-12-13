import { SearchIcon, XIcon } from '@/components/icons'
import * as React from 'react'

import { cn } from '@/lib/utils'

export function SearchBar({
    value,
    defaultValue = '',
    onValueChange,
    onSubmit,
    placeholder = 'Search for food, orders, or customers...',
    shortcut,
    className,
}: {
    value?: string
    defaultValue?: string
    onValueChange?: (value: string) => void
    onSubmit?: (value: string) => void
    placeholder?: string
    /** Key hint at the end, e.g. "⌘ K"; Cmd/Ctrl+K focuses the field. */
    shortcut?: string
    className?: string
}) {
    const ref = React.useRef<HTMLInputElement>(null)
    const [inner, setInner] = React.useState(defaultValue)
    const query = value ?? inner
    const change = (next: string) => {
        setInner(next)
        onValueChange?.(next)
    }

    React.useEffect(() => {
        if (!shortcut) return
        const onKey = (event: KeyboardEvent) => {
            if (event.key.toLowerCase() !== 'k' || !(event.metaKey || event.ctrlKey)) return
            event.preventDefault()
            ref.current?.focus()
        }
        window.addEventListener('keydown', onKey)
        return () => window.removeEventListener('keydown', onKey)
    }, [shortcut])

    return (
        <form
            role="search"
            className={cn(
                'flex h-[38px] w-full items-center gap-3 rounded-full border border-transparent bg-card pr-2.5 pl-4 shadow-e1 transition-colors focus-within:border-ring focus-within:ring-3 focus-within:ring-ring/30 hover:border-input',
                className,
            )}
            onSubmit={(event) => {
                event.preventDefault()
                onSubmit?.(query)
            }}
        >
            <SearchIcon className="size-[18px] shrink-0 text-foreground" aria-hidden="true" />
            <input
                ref={ref}
                type="search"
                aria-label={placeholder}
                value={query}
                onChange={(event) => change(event.target.value)}
                onKeyDown={(event) => {
                    if (event.key === 'Escape' && query) {
                        event.preventDefault()
                        change('')
                    }
                }}
                placeholder={placeholder}
                className="min-w-0 flex-1 bg-transparent text-body-sm text-foreground outline-none placeholder:text-muted-foreground [&::-webkit-search-cancel-button]:hidden"
            />
            {query ? (
                <button
                    type="button"
                    aria-label="Clear search"
                    onClick={() => {
                        change('')
                        ref.current?.focus()
                    }}
                    className="flex size-6 shrink-0 items-center justify-center rounded-full text-muted-foreground outline-none hover:bg-accent hover:text-accent-foreground focus-visible:ring-3 focus-visible:ring-ring/30"
                >
                    <XIcon className="size-3.5" />
                </button>
            ) : (
                shortcut && <kbd className="shrink-0 rounded-xs bg-secondary px-1.5 py-1 font-sans text-overline font-normal text-muted-foreground">{shortcut}</kbd>
            )}
        </form>
    )
}
