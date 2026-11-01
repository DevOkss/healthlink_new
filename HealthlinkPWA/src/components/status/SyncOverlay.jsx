import { createPortal } from 'react-dom'
import { RefreshCw } from 'lucide-react'

// Blocking progress overlay for an outbox push. Fixed to the viewport (portal)
// so it sits above cards, drawers and modals no matter which sync button
// started the run.
export function SyncOverlay({ open, title = 'Syncing records', done = 0, total = 0, failed = 0 }) {
  if (!open) return null
  const pct = total > 0 ? Math.min(100, Math.round((done / total) * 100)) : 0
  return createPortal(
    <div
      className="fixed inset-0 z-[150] flex items-center justify-center bg-slate-900/60 p-4 backdrop-blur-[2px]"
      role="dialog"
      aria-modal="true"
      aria-busy="true"
      aria-label={title}
    >
      <div className="w-full max-w-sm rounded-xl bg-white p-6 shadow-xl">
        <div className="flex items-center gap-3">
          <span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-lightprimary text-primary">
            <RefreshCw size={20} className="animate-spin" />
          </span>
          <div className="min-w-0">
            <p className="font-semibold text-slate-900">{title}</p>
            <p className="text-xs text-bodytext" aria-live="polite">
              {total > 0
                ? `${done} of ${total} queued record${total === 1 ? '' : 's'} processed`
                : 'Preparing queued records…'}
            </p>
          </div>
        </div>
        <div
          className="mt-4 h-2 overflow-hidden rounded-full bg-slate-100"
          role="progressbar"
          aria-valuemin={0}
          aria-valuemax={total || undefined}
          aria-valuenow={total > 0 ? done : undefined}
        >
          <div
            className={`h-full rounded-full bg-primary transition-[width] duration-300 ${total === 0 ? 'w-1/3 animate-pulse' : ''}`}
            style={total > 0 ? { width: `${pct}%` } : undefined}
          />
        </div>
        <div className="mt-2 flex items-center justify-between text-xs text-bodytext">
          <span>{total > 0 ? `${pct}%` : 'Please wait'}</span>
          {failed > 0 && <span className="font-medium text-error">{failed} need review</span>}
        </div>
        <p className="mt-4 text-xs text-bodytext">Keep this screen open while syncing finishes.</p>
      </div>
    </div>,
    document.body,
  )
}
