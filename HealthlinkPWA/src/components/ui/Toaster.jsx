/* eslint-disable react-refresh/only-export-components -- context + hook live with the provider by design */
import { createContext, useCallback, useContext, useState } from 'react'
import { CheckCircle2, AlertCircle, Info, X } from 'lucide-react'

const ToastCtx = createContext(null)
let seq = 0

const TONES = {
  success: { bar: 'border-emerald-500', icon: <CheckCircle2 size={18} className="text-emerald-600" /> },
  error: { bar: 'border-error', icon: <AlertCircle size={18} className="text-error" /> },
  info: { bar: 'border-primary', icon: <Info size={18} className="text-primary" /> },
}

export function ToastProvider({ children }) {
  const [toasts, setToasts] = useState([])

  const dismiss = useCallback((key) => {
    setToasts((t) => t.filter((x) => x.key !== key))
  }, [])

  // Duration is optional (ms) — callers that omit it get the app-wide 4.5s
  // default, so every existing call site behaves exactly as before (T4b/F2).
  const push = useCallback((tone, message, duration) => {
    const key = ++seq
    setToasts((t) => [...t.slice(-3), { key, tone, message }])
    setTimeout(() => dismiss(key), duration || 4500)
  }, [dismiss])

  const api = {
    success: (message, duration) => push('success', message, duration),
    error: (message, duration) => push('error', message, duration),
    info: (message, duration) => push('info', message, duration),
  }

  return (
    <ToastCtx.Provider value={api}>
      {children}
      <div className="pointer-events-none fixed right-4 top-4 z-[200] flex w-80 max-w-[calc(100vw-2rem)] flex-col gap-2" role="status" aria-live="polite">
        {toasts.map((t) => (
          <div
            key={t.key}
            className={`pointer-events-auto flex items-start gap-2.5 rounded-lg border border-ld border-l-4 bg-white p-3.5 shadow-lg ${TONES[t.tone].bar}`}
          >
            <span className="mt-0.5 shrink-0">{TONES[t.tone].icon}</span>
            <p className="flex-1 text-sm text-slate-800">{t.message}</p>
            <button onClick={() => dismiss(t.key)} className="rounded p-0.5 text-bodytext hover:text-slate-800" aria-label="Dismiss">
              <X size={14} />
            </button>
          </div>
        ))}
      </div>
    </ToastCtx.Provider>
  )
}

export const useToast = () => useContext(ToastCtx)
