import { useEffect, useRef, useState } from 'react'
import { RefreshCw, WifiOff, AlertTriangle } from 'lucide-react'
import { pendingCount, attentionItems, lastSync } from '../../services/db'
import { syncOutbox } from '../../services/sync'
import { Badge } from '../ui/ui'
import { useToast } from '../ui/Toaster'
import { SyncOverlay } from './SyncOverlay'

export function SyncBadge({ compact = false }) {
  const [s, setS] = useState({ pending: 0, attention: [], last: null, busy: false })
  const [progress, setProgress] = useState(null)
  const toast = useToast()
  const syncing = useRef(false)

  const refresh = async () => {
    const pending = await pendingCount()
    const attention = await attentionItems()
    const last = await lastSync()
    setS((v) => ({ ...v, pending, attention, last }))
  }

  // Push queued offline records to the server (§12). Manual only — taps on
  // "Sync now", per-family Sync, or Sync-all. Never automatic.
  const doSync = async () => {
    if (syncing.current) return
    const count = await pendingCount()
    if (count === 0) { await refresh(); return }
    syncing.current = true
    setS((v) => ({ ...v, busy: true }))
    setProgress({ done: 0, total: count, failed: 0 })
    try {
      const { ok, failed, total } = await syncOutbox((p) => setProgress({ done: p.ok + p.failed, total: p.total, failed: p.failed }))
      await refresh()
      if (total > 0) {
        if (failed > 0) toast.error(`${ok} synced, ${failed} need review — see Data Collection.`)
        else toast.success(`Synced ${ok} queued record${ok === 1 ? '' : 's'}.`);
      }
    } finally {
      syncing.current = false
      setProgress(null)
      setS((v) => ({ ...v, busy: false }))
    }
  }

  useEffect(() => {
    let alive = true
    const refreshNow = () => { if (alive) refresh() }
    const t0 = setTimeout(refreshNow, 0)
    const t = setInterval(refreshNow, 8000)
    window.addEventListener('healthlink:outbox-changed', refreshNow)
    return () => {
      alive = false
      clearTimeout(t0)
      clearInterval(t)
      window.removeEventListener('healthlink:outbox-changed', refreshNow)
    }
  }, [])

  return (
    <span className="flex items-center gap-2 text-xs" title={s.last ? `Last sync: ${new Date(s.last).toLocaleString()}` : 'Never synced'}>
      {!navigator.onLine && (
        <Badge tone="red"><WifiOff size={12} /> Offline</Badge>
      )}
      <Badge tone={s.pending ? 'amber' : 'green'}>
        {s.pending ? `${s.pending} unsynced` : 'Synced'}
      </Badge>
      {s.attention.length > 0 && (
        <Badge tone="red" className="!gap-1" title={s.attention.slice(0, 3).map((f) => `${f.entity}: ${f.lastError || 'failed'}`).join('\n')}>
          <AlertTriangle size={12} /> {s.attention.length} need review
        </Badge>
      )}
      {!compact && s.last && <span className="text-bodytext">Last: {new Date(s.last).toLocaleString()}</span>}
      <button
        onClick={() => doSync()}
        disabled={s.busy || !s.pending}
        className="flex items-center gap-1 rounded-md px-2 py-1.5 text-bodytext hover:bg-lightprimary hover:text-primary disabled:opacity-40"
      >
        <RefreshCw size={14} className={s.busy ? 'animate-spin' : ''} />
        {!compact && (s.busy ? 'Syncing…' : 'Sync now')}
      </button>
      <SyncOverlay open={!!progress} done={progress?.done} total={progress?.total} failed={progress?.failed} />
    </span>
  )
}
