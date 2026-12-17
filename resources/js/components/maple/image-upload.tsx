import { AlertIcon, ImageIcon, TrashIcon, UploadIcon } from '@/components/icons'
import * as React from 'react'

import { Button } from '@/components/ui/button'
import { cn } from '@/lib/utils'

/** Drop zone with empty, dragging, filled (preview + Change/Remove) and error states. */
export function ImageUpload({
    value,
    onFile,
    onRemove,
    error,
    maxSizeMb = 2,
    hint = 'JPG or PNG, square',
    className,
    zoneClassName,
}: {
    /** URL of the current image; shows the filled state. */
    value?: string
    onFile: (file: File) => void
    onRemove?: () => void
    /** Server or caller error; client-side size/type errors are shown too. */
    error?: string
    maxSizeMb?: number
    /** The empty zone's second line, before the size limit. */
    hint?: string
    className?: string
    /** Overrides for the drop zone itself, e.g. a shorter height inside a side panel. */
    zoneClassName?: string
}) {
    const input = React.useRef<HTMLInputElement>(null)
    const [dragging, setDragging] = React.useState(false)
    const [localError, setLocalError] = React.useState<string>()
    const message = localError ?? error

    const accept = (file?: File) => {
        if (!file) return
        if (!/^image\/(jpeg|png|webp)$/.test(file.type)) return setLocalError(`${file.name} is not a JPG, PNG or WebP image.`)
        if (file.size > maxSizeMb * 1024 * 1024) return setLocalError(`${file.name} is ${(file.size / 1024 / 1024).toFixed(1)} MB. Use a file up to ${maxSizeMb} MB.`)
        setLocalError(undefined)
        onFile(file)
    }

    return (
        <div className={cn('flex w-full flex-col gap-2', className)}>
            <div
                onDragOver={(e) => {
                    e.preventDefault()
                    setDragging(true)
                }}
                onDragLeave={() => setDragging(false)}
                onDrop={(e) => {
                    e.preventDefault()
                    setDragging(false)
                    accept(e.dataTransfer.files[0])
                }}
                className={cn(
                    'relative flex h-[200px] flex-col items-center justify-center gap-2 overflow-hidden rounded-lg p-5 text-center',
                    value ? 'bg-secondary' : dragging ? 'bg-accent' : message ? 'bg-card' : 'bg-secondary',
                    zoneClassName,
                )}
            >
                {!value && (
                    // An SVG stroke, not a CSS border: the design's dash is 6 on / 4 off at 1.5px.
                    <svg aria-hidden="true" className={cn('pointer-events-none absolute inset-0 size-full', dragging ? 'text-primary' : message ? 'text-destructive' : 'text-input')}>
                        <rect x=".75" y=".75" rx="15.25" fill="none" stroke="currentColor" strokeWidth="1.5" strokeDasharray="6 4" style={{ width: 'calc(100% - 1.5px)', height: 'calc(100% - 1.5px)' }} />
                    </svg>
                )}
                <input ref={input} type="file" accept="image/png,image/jpeg,image/webp" className="sr-only" aria-label="Upload photo" onChange={(e) => accept(e.target.files?.[0])} />
                {value ? (
                    <>
                        <img src={value} alt="Uploaded photo" className="absolute inset-0 size-full object-cover" />
                        <div className="absolute right-4 bottom-4 flex gap-2">
                            <Button type="button" variant="secondary" size="sm" onClick={() => input.current?.click()}>
                                Change
                            </Button>
                            <Button type="button" variant="secondary" size="sm" onClick={onRemove}>
                                <TrashIcon />
                                Remove
                            </Button>
                        </div>
                    </>
                ) : (
                    <button type="button" onClick={() => input.current?.click()} className="flex flex-col items-center gap-2 rounded-lg outline-none focus-visible:ring-3 focus-visible:ring-ring/30">
                        <span className="flex size-12 items-center justify-center rounded-full bg-card">
                            {dragging ? <UploadIcon className={cn('size-[22px]', 'text-primary')} /> : <ImageIcon className={cn('size-[22px]', message ? 'text-destructive' : 'text-primary')} />}
                        </span>
                        <span className={cn('text-body-strong', dragging ? 'text-link' : 'text-foreground')}>{dragging ? 'Drop to upload' : 'Drop a photo here or browse'}</span>
                        <span className="text-caption text-muted-foreground">{hint}, up to {maxSizeMb} MB</span>
                    </button>
                )}
            </div>
            {message && (
                <p role="alert" className="flex items-center gap-1.5 text-caption text-destructive">
                    <AlertIcon className="size-3.5" />
                    {message}
                </p>
            )}
        </div>
    )
}
