// Single source for Indonesian display formats. Keep presentation rules here, not in pages.
const rupiah = new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 })
const number = new Intl.NumberFormat('id-ID')
const dateTime = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Jakarta' })
const dateOnly = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeZone: 'Asia/Jakarta' })

type Maybe<T> = T | null | undefined

function parse(value: string) {
  // PostgreSQL timestamps arrive as "2026-01-01 10:00:00.123456+07"; normalise to ISO 8601.
  return new Date(value.replace(' ', 'T').replace(/([+-]\d{2})$/, '$1:00').replace(/(\.\d{3})\d+/, '$1'))
}

export function formatRupiah(value: Maybe<number>) {
  return value == null ? '—' : rupiah.format(value)
}

export function formatCompactRupiah(value: number) {
  if (value >= 1_000_000_000) return `Rp ${(value / 1_000_000_000).toLocaleString('id-ID', { maximumFractionDigits: 1 })} M`
  if (value >= 1_000_000) return `Rp ${(value / 1_000_000).toLocaleString('id-ID', { maximumFractionDigits: 1 })} jt`
  return rupiah.format(value)
}

export function formatNumber(value: Maybe<number>) {
  return value == null ? '—' : number.format(value)
}

/** Signed quantity for ledgers: "+12", "−3", "0". */
export function formatSigned(value: Maybe<number>) {
  if (value == null) return '—'
  if (value === 0) return '0'
  return `${value > 0 ? '+' : '−'}${number.format(Math.abs(value))}`
}

/** Date and time in WIB, e.g. "2 Des 2026, 14.05 WIB". Far-future sentinels mean "no deadline". */
export function formatDateTime(value: Maybe<string>) {
  if (!value) return '—'
  if (value.startsWith('9999')) return 'Tanpa batas'
  const date = parse(value)
  return Number.isNaN(date.getTime()) ? value : `${dateTime.format(date)} WIB`
}

export function formatDate(value: Maybe<string>) {
  if (!value) return '—'
  // Plain calendar dates must not shift across time zones.
  const date = /^\d{4}-\d{2}-\d{2}$/.test(value) ? new Date(`${value}T00:00:00+07:00`) : parse(value)
  return Number.isNaN(date.getTime()) ? value : dateOnly.format(date)
}

/** Basis points to percent: 1100 → "11%". */
export function formatBps(value: Maybe<number>) {
  return value == null ? '—' : `${(value / 100).toLocaleString('id-ID', { maximumFractionDigits: 2 })}%`
}

export function formatWeight(grams: Maybe<number>) {
  if (grams == null) return '—'
  return grams >= 1000 ? `${(grams / 1000).toLocaleString('id-ID', { maximumFractionDigits: 2 })} kg` : `${number.format(grams)} g`
}

export function formatFileSize(bytes: Maybe<number>) {
  if (bytes == null) return '—'
  if (bytes >= 1_048_576) return `${(bytes / 1_048_576).toLocaleString('id-ID', { maximumFractionDigits: 1 })} MB`
  return `${Math.max(1, Math.round(bytes / 1024)).toLocaleString('id-ID')} KB`
}

/** `<input type="datetime-local">` value (browser local time) to ISO 8601, or '' when incomplete. */
export function localInputToIso(value: string) {
  return value && Number.isFinite(Date.parse(value)) ? new Date(value).toISOString() : ''
}
