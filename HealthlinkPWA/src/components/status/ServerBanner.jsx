import { useEffect, useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { WifiOff, ServerCrash, RefreshCw } from 'lucide-react'
import api from '../../services/api'

// Persistent banner shown when the browser is offline or the API server
// cannot be reached — so a dead connection reads as a message, never as
// an endlessly spinning list.
export function ServerBanner() {
  const qc = useQueryClient()
  const [browserOffline, setBrowserOffline] = useState(() => !navigator.onLine)
  const [serverDown, setServerDown] = useState(false)
  const [checking, setChecking] = useState(false)

  useEffect(() => {
    const onOnline = () => { setBrowserOffline(false); setServerDown(false) }
    const onOffline = () => setBrowserOffline(true)
    const onUnreachable = () => setServerDown(true)
    const onReachable = () => setServerDown(false)
    window.addEventListener('online', onOnline)
    window.addEventListener('offline', onOffline)
    window.addEventListener('healthlink:server-unreachable', onUnreachable)
    window.addEventListener('healthlink:server-reachable', onReachable)
    return () => {
      window.removeEventListener('online', onOnline)
      window.removeEventListener('offline', onOffline)
      window.removeEventListener('healthlink:server-unreachable', onUnreachable)
      window.removeEventListener('healthlink:server-reachable', onReachable)
    }
  }, [])

  if (!browserOffline && !serverDown) return null

  const retry = async () => {
    setChecking(true)
    try {
      await api.get('/dashboard')
      setServerDown(false)
      await qc.refetchQueries({ type: 'active' })
    } catch {
      // stays visible; the interceptor already re-flagged unreachable
    } finally {
      setChecking(false)
    }
  }

  return (
    <div className={`border-b px-4 py-2.5 sm:px-6 ${browserOffline ? 'border-amber-200 bg-lightwarning' : 'border-red-200 bg-lighterror'}`}>
      <div className="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-2">
        <p className={`flex items-center gap-2 text-sm font-medium ${browserOffline ? 'text-amber-800' : 'text-error'}`}>
          {browserOffline ? <WifiOff size={16} /> : <ServerCrash size={16} />}
          {browserOffline
            ? 'You are offline. New records are stored on this device and will sync when you reconnect.'
            : 'Cannot reach the server. Showing what is stored locally — your queued records are safe.'}
        </p>
        {!browserOffline && (
          <button
            onClick={retry}
            disabled={checking}
            className="flex items-center gap-1.5 rounded-md bg-white px-3 py-1.5 text-xs font-medium text-slate-700 shadow-sm hover:text-primary disabled:opacity-50"
          >
            <RefreshCw size={13} className={checking ? 'animate-spin' : ''} />
            {checking ? 'Retrying…' : 'Retry connection'}
          </button>
        )}
      </div>
    </div>
  )
}
