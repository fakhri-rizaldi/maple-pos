import { formatRupiah } from '@/lib/money'
import { cn } from '@/lib/utils'

export function Money({ amount, className }: { amount: number; className?: string }) {
    return <span className={cn('tabular-nums', className)}>{formatRupiah(amount)}</span>
}
