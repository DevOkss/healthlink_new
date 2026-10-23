import { RefreshCw, CloudOff } from 'lucide-react'
import { Spinner } from '../ui/ui'

export function DataTable({ columns, rows, loading, emptyTitle, error, onRetry, onRowClick }) {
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
  return (
    <div className="overflow-x-auto rounded-xl border border-ld bg-white">
      <table className="min-w-full text-sm">
        <thead>
          <tr className="border-b border-ld text-left">
            {columns.map((c) => (
              <th key={c.key} scope="col" className="px-4 py-3 text-xs font-medium uppercase tracking-wide text-bodytext">{c.label}</th>
            ))}
          </tr>
        </thead>
        <tbody>
          {rows.map((r, i) => (
            <tr
              key={r.id || i}
              onClick={onRowClick ? () => onRowClick(r) : undefined}
              className={`border-b border-ld last:border-0 ${onRowClick ? 'cursor-pointer hover:bg-slate-50' : 'hover:bg-slate-50'}`}
            >
              {columns.map((c) => (
                <td key={c.key} className="whitespace-nowrap px-4 py-3 text-slate-700">{c.render ? c.render(r) : r[c.key]}</td>
              ))}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  )
}
