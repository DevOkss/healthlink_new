import { useEffect, useRef, useState } from 'react'
import { Check, ChevronDown, X } from 'lucide-react'

// Multi-select dropdown. A native <select multiple> is unusable on touch —
// it opens a full-screen picker with no visible selection — so this is a
// checkbox list behind a summary button.
export function MultiSelect({ options = [], value = [], onChange, allLabel = 'All', ariaLabel, maxWidth = 220, searchable }) {
  const [open, setOpen] = useState(false)
  const [q, setQ] = useState('')
  const ref = useRef(null)
  const selected = value.map(String)

  useEffect(() => {
    if (!open) return undefined
    const onDown = (e) => { if (ref.current && !ref.current.contains(e.target)) setOpen(false) }
    const onKey = (e) => { if (e.key === 'Escape') setOpen(false) }
    document.addEventListener('mousedown', onDown)
    document.addEventListener('keydown', onKey)
    return () => {
      document.removeEventListener('mousedown', onDown)
      document.removeEventListener('keydown', onKey)
    }
  }, [open])

  const toggle = (id) => {
    const s = selected.includes(String(id))
    onChange(s ? value.filter((v) => String(v) !== String(id)) : [...value, id])
  }

  const shown = !searchable || !q.trim()
    ? options
    : options.filter((o) => String(o.label).toLowerCase().includes(q.trim().toLowerCase()))

  const summary = selected.length === 0
    ? allLabel
    : selected.length === 1
      ? options.find((o) => String(o.id) === selected[0])?.label ?? '1 selected'
      : `${selected.length} selected`

  return (
    <div className="relative" ref={ref}>
      <button
        type="button"
        onClick={() => { setOpen((o) => !o); setQ('') }}
        aria-label={ariaLabel}
        aria-expanded={open}
        className="form-control flex w-full items-center justify-between gap-2 text-left"
        style={{ maxWidth }}
      >
        <span className={`truncate ${selected.length === 0 ? 'text-bodytext' : 'text-slate-800'}`}>{summary}</span>
        <ChevronDown size={15} className="shrink-0 text-bodytext" />
      </button>

      {open && (
        <div className="absolute z-30 mt-1 w-full min-w-56 rounded-lg border border-ld bg-white py-1 shadow-lg">
          {searchable && (
            <input
              autoFocus
              className="mx-2 mb-1 w-[calc(100%-1rem)] rounded-md border border-ld px-2 py-1 text-xs"
              placeholder="Filter…"
              value={q}
              onChange={(e) => setQ(e.target.value)}
            />
          )}
          <div className="max-h-60 overflow-y-auto">
            {shown.map((o) => {
              const on = selected.includes(String(o.id))
              return (
                <button
                  key={o.id}
                  type="button"
                  onClick={() => toggle(o.id)}
                  className="flex w-full items-center gap-2 px-3 py-1.5 text-left text-sm text-slate-700 hover:bg-lightprimary"
                >
                  <span className={`flex h-4 w-4 shrink-0 items-center justify-center rounded border ${on ? 'border-primary bg-primary text-white' : 'border-ld'}`}>
                    {on && <Check size={12} />}
                  </span>
                  <span className="truncate">{o.label}</span>
                </button>
              )
            })}
            {shown.length === 0 && <p className="px-3 py-2 text-xs text-bodytext">No matches.</p>}
          </div>
          {selected.length > 0 && (
            <div className="mt-1 flex items-center justify-between border-t border-ld px-3 pt-1.5">
              <span className="text-[11px] text-bodytext">{selected.length} selected</span>
              <button type="button" onClick={() => onChange([])} className="flex items-center gap-1 text-[11px] text-bodytext hover:text-error">
                <X size={11} /> Clear
              </button>
            </div>
          )}
        </div>
      )}
    </div>
  )
}
