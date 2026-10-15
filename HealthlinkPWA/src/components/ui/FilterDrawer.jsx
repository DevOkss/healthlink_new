import { useEffect } from 'react'
import { X } from 'lucide-react'
import { Button } from './ui'

// Right-side filter drawer. A filter bar with a dozen controls wraps into two
// or three rows on a tablet and pushes the table off-screen; this keeps the
// page header to one button and gives the filters room to breathe.
export function FilterDrawer({ open, onClose, activeCount = 0, onClear, children }) {
  useEffect(() => {
    if (!open) return undefined
    const onKey = (e) => { if (e.key === 'Escape') onClose() }
    document.addEventListener('keydown', onKey)
    // Stop the page behind the drawer from scrolling with it.
    const prev = document.body.style.overflow
    document.body.style.overflow = 'hidden'
    return () => {
      document.removeEventListener('keydown', onKey)
      document.body.style.overflow = prev
    }
  }, [open, onClose])

  return (
    <div className={`fixed inset-0 z-40 flex justify-end ${open ? '' : 'pointer-events-none'}`} aria-hidden={!open}>
      <div
        onClick={onClose}
        className={`absolute inset-0 bg-black/40 transition-opacity duration-200 ${open ? 'opacity-100' : 'opacity-0'}`}
      />
      <aside
        role="dialog"
        aria-modal="true"
        aria-label="Filters"
        className={`relative flex h-full w-full max-w-sm flex-col bg-white shadow-xl transition-transform duration-200 ${open ? 'translate-x-0' : 'translate-x-full'}`}
      >
        <div className="flex shrink-0 items-center justify-between border-b border-ld px-4 py-3">
          <h2 className="card-title flex items-center gap-2">
            Filters
            {activeCount > 0 && (
              <span className="rounded-full bg-primary px-2 py-0.5 text-xs font-medium text-white">{activeCount}</span>
            )}
          </h2>
          <button onClick={onClose} className="rounded-full p-1.5 text-bodytext hover:bg-slate-100" aria-label="Close filters">
            <X size={18} />
          </button>
        </div>

        <div className="min-h-0 flex-1 space-y-4 overflow-y-auto p-4">{children}</div>

        <div className="flex shrink-0 items-center justify-between gap-2 border-t border-ld px-4 py-3">
          <Button variant="outline" size="sm" onClick={onClear} disabled={!activeCount}>Clear all</Button>
          <Button size="sm" onClick={onClose}>Show results</Button>
        </div>
      </aside>
    </div>
  )
}

// A labelled control inside the drawer.
export function FilterField({ label, children }) {
  return (
    <div>
      <span className="mb-1.5 block text-sm font-semibold text-slate-700">{label}</span>
      {children}
    </div>
  )
}
