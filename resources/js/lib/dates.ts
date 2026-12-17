const format = (options: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat('en-GB', { timeZone: 'UTC', ...options })
const utc = (iso: string) => new Date(`${iso}T00:00:00Z`)

/** "Fri 11" */
export const dayLabel = (iso: string) => format({ weekday: 'short', day: 'numeric' }).format(utc(iso))
/** "Sat, 12 Dec" */
export const dayMonth = (iso: string) => `${format({ weekday: 'short' }).format(utc(iso))}, ${format({ day: 'numeric', month: 'short' }).format(utc(iso))}`
/** "Monday, 7 Dec 2026" */
export const longDate = (iso: string) => `${format({ weekday: 'long' }).format(utc(iso))}, ${format({ day: 'numeric', month: 'short', year: 'numeric' }).format(utc(iso))}`
/** "Wed" */
export const weekday = (iso: string) => format({ weekday: 'short' }).format(utc(iso))
/** The Monday to Sunday around a date: "7–13 December 2026" */
export function weekOf(iso: string) {
    const monday = utc(iso)
    monday.setUTCDate(monday.getUTCDate() - ((monday.getUTCDay() + 6) % 7))
    const sunday = new Date(monday.getTime() + 6 * 864e5)
    return format({ day: 'numeric', month: 'long', year: 'numeric' }).formatRange(monday, sunday).replace(/(\d)\s*–\s*(\d)/, '$1–$2')
}
