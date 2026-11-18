import { useState } from 'react'
import { RefreshCw, CloudOff, ArrowUp, ArrowDown, ArrowUpDown, ChevronLeft, ChevronRight } from 'lucide-react'
import { Spinner } from '../ui/ui'

const PAGE_SIZES = [10, 25, 50, 100]

const valueOf = (row, col) => (col.sortValue ? col.sortValue(row) : row[col.key])

// A-Z / 0-9 ordering for every column. Numbers compare numerically, dates in
// ISO form and names compare naturally; blank values sink to the bottom.
function compare(a, b) {
  if (a == null && b == null) return 0
  if (a == null) return 1
  if (b == null) return -1
  if (typeof a === 'number' && typeof b === 'number') return a - b
  if (typeof a === 'boolean' || typeof b === 'boolean') return Number(a) - Number(b)
  const na = Number(a)
  const nb = Number(b)
  if (String(a).trim() !== '' && String(b).trim() !== '' && !Number.isNaN(na) && !Number.isNaN(nb)) return na - nb
  return String(a).localeCompare(String(b), undefined, { numeric: true, sensitivity: 'base' })
}

export function DataTable({ columns, rows, loading, emptyTitle, error, onRetry, onRowClick, initialSort, pageSize = 10 }) {
  const firstSortable = initialSort || columns.find((c) => c.key && c.label)?.key
  const [sort, setSort] = useState({ key: firstSortable || null, dir: 'asc' })
  const [page, setPage] = useState(1)
  const [size, setSize] = useState(pageSize)

  if (loading) {
    return (
      <div className="flex items-center justify-center gap-2 rounded-xl border border-ld bg-white p-10 text-sm text-bodytext">
        <Spinner /> Loading…
      </div>
    )
  }
  if (error) {
    return (
      <div className="rounded-xl border border-ld bg-white p-10 text-center">
        <CloudOff size={28} className="mx-auto text-bodytext" />
        <p className="mt-2 font-medium text-slate-800">Could not load records</p>
        <p className="mx-auto mt-1 max-w-sm text-sm text-bodytext">
          {!navigator.onLine
            ? 'You appear to be offline. Reconnect and try again — anything you saved is queued on this device.'
            : 'The server could not be reached. Your queued records are safe on this device.'}
        </p>
        {onRetry && (
          <button
            onClick={onRetry}
            className="mx-auto mt-4 flex items-center gap-1.5 rounded-md bg-primary px-4 py-2 text-sm font-medium text-white hover:bg-primary-emphasis"
          >
            <RefreshCw size={15} /> Try again
          </button>
        )}
      </div>
    )
  }
  if (!rows?.length) {
    return (
      <div className="rounded-xl border border-dashed border-ld bg-white p-10 text-center text-sm text-bodytext">
        {emptyTitle || 'No records found'}
      </div>
    )
  }

  const sortCol = columns.find((c) => c.key === sort.key)
  const sorted = sortCol
    ? [...rows].sort((a, b) => compare(valueOf(a, sortCol), valueOf(b, sortCol)) * (sort.dir === 'asc' ? 1 : -1))
    : rows
  const totalPages = Math.max(1, Math.ceil(sorted.length / size))
  const safePage = Math.min(page, totalPages)
  const start = (safePage - 1) * size
  const visible = sorted.slice(start, start + size)

  const toggleSort = (key) => {
    setPage(1)
    setSort((s) => (s.key === key ? { key, dir: s.dir === 'asc' ? 'desc' : 'asc' } : { key, dir: 'asc' }))
  }

  const from = Math.max(1, Math.min(safePage - 2, totalPages - 4))
  const to = Math.min(totalPages, from + 4)
  const pageNumbers = []
  for (let p = from; p <= to; p++) pageNumbers.push(p)

  return (
    <div className="overflow-hidden rounded-xl border border-ld bg-white">
      <div className="overflow-x-auto">
        <table className="min-w-full text-sm">
          <thead>
            <tr className="border-b border-ld text-left">
              {columns.map((c) => {
                const active = sort.key === c.key
                const sortable = c.sortable !== false && !!c.key && !!c.label
                return (
                  <th
                    key={c.key}
                    scope="col"
                    aria-sort={active ? (sort.dir === 'asc' ? 'ascending' : 'descending') : 'none'}
                    className="px-4 py-3 text-xs font-medium uppercase tracking-wide text-bodytext"
                  >
                    {sortable ? (
                      <button
                        type="button"
                        onClick={() => toggleSort(c.key)}
                        className={`inline-flex items-center gap-1 uppercase tracking-wide transition-colors hover:text-primary ${active ? 'text-primary' : ''}`}
                        title={`Sort by ${c.label} ${active && sort.dir === 'asc' ? 'Z-A' : 'A-Z'}`}
                      >
                        {c.label}
                        {active
                          ? sort.dir === 'asc' ? <ArrowUp size={12} /> : <ArrowDown size={12} />
                          : <ArrowUpDown size={12} className="opacity-40" />}
                      </button>
                    ) : c.label}
                  </th>
                )
              })}
            </tr>
          </thead>
          <tbody>
            {visible.map((r, i) => (
              <tr
                key={r.id || `${start}-${i}`}
                onClick={onRowClick ? () => onRowClick(r) : undefined}
                className={`border-b border-ld last:border-0 ${onRowClick ? 'cursor-pointer' : ''} hover:bg-slate-50`}
              >
                {columns.map((c) => (
                  <td key={c.key} className="whitespace-nowrap px-4 py-3 text-slate-700">{c.render ? c.render(r) : r[c.key]}</td>
                ))}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      <div className="flex flex-wrap items-center justify-between gap-2 border-t border-ld px-4 py-2.5 text-xs text-bodytext">
        <span>Showing {start + 1}–{Math.min(start + size, sorted.length)} of {sorted.length}</span>
        <div className="flex items-center gap-1.5">
          <select
            className="rounded-md border border-ld bg-white px-2 py-1 text-xs text-slate-700"
            value={size}
            onChange={(e) => { setSize(+e.target.value); setPage(1) }}
            aria-label="Rows per page"
          >
            {PAGE_SIZES.map((n) => <option key={n} value={n}>{n} / page</option>)}
          </select>
          <button
            type="button"
            onClick={() => setPage(safePage - 1)}
            disabled={safePage === 1}
            className="rounded-md border border-ld p-1 hover:text-primary disabled:cursor-not-allowed disabled:opacity-40"
            aria-label="Previous page"
          >
            <ChevronLeft size={14} />
          </button>
          {pageNumbers.map((p) => (
            <button
              key={p}
              type="button"
              onClick={() => setPage(p)}
              className={`min-w-6 rounded-md border px-1.5 py-1 ${p === safePage ? 'border-primary bg-lightprimary font-semibold text-primary' : 'border-ld hover:text-primary'}`}
            >
              {p}
            </button>
          ))}
          <button
            type="button"
            onClick={() => setPage(safePage + 1)}
            disabled={safePage === totalPages}
            className="rounded-md border border-ld p-1 hover:text-primary disabled:cursor-not-allowed disabled:opacity-40"
            aria-label="Next page"
          >
            <ChevronRight size={14} />
          </button>
        </div>
      </div>
    </div>
  )
}
