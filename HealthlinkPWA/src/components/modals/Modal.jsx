import { X } from 'lucide-react'

export function Modal({ open, onClose, title, children, actions, size = 'md' }) {
  if (!open) return null
  // Dialogs that hold wide tables (submission review) opt into a larger frame.
  const width = { sm: 'max-w-md', md: 'max-w-lg', lg: 'max-w-3xl', xl: 'max-w-5xl' }[size] || 'max-w-lg'
  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="dialog" aria-modal="true">
      <div className={`flex max-h-[90vh] w-full ${width} flex-col rounded-lg bg-white p-6 shadow-lg`}>
        <div className="mb-4 flex shrink-0 items-center justify-between">
          <h2 className="card-title">{title}</h2>
          <button onClick={onClose} className="rounded-full p-1.5 text-bodytext hover:bg-slate-100" aria-label="Close">
            <X size={18} />
          </button>
        </div>
        <div className="min-h-0 flex-1 overflow-y-auto">{children}</div>
        {actions && <div className="mt-5 flex shrink-0 flex-wrap justify-end gap-2">{actions}</div>}
      </div>
    </div>
  )
}

export function Field({ label, error, children }) {
  return (
    <label className="block">
      <span className="mb-1.5 block text-sm font-semibold text-slate-700">{label}</span>
      {children}
      {error && <span className="mt-1 block text-xs text-error">{error}</span>}
    </label>
  )
}
