import { useEffect } from 'react'
import { QueryClient, QueryClientProvider, useQueryClient } from '@tanstack/react-query'
import { BrowserRouter } from 'react-router-dom'
import { AuthProvider } from '../services/auth'
import { ToastProvider } from '../components/ui/Toaster'

const qc = new QueryClient({ defaultOptions: { queries: { retry: 1, staleTime: 30_000 } } })

// Any queued push that reaches the server changes server-side data, so every
// view derived from it must be refetched. Sync can be triggered from Data
// Collection, the per-family Sync button, or the header Sync now — doing this
// in one place means those routes don't each have to remember to invalidate.
// Previously only Data Collection refreshed its own caches, so a household
// edited there and synced stayed stale on /households (30s staleTime served
// the pre-sync list, which excluded the record).
const SYNC_INVALIDATES = [
  'households-ready', 'households-official', 'households-all', 'households', 'family', 'families',
  'service-ready', 'service-official', 'service',
  'members', 'submissions', 'submission', 'dashboard',
  'records', 'wra', 'analytics',
  'cache-families', 'cache-households', 'cache-members', 'cache-service',
  'local-families', 'local-service', 'outbox-pending',
]

function SyncInvalidator() {
  const client = useQueryClient()
  useEffect(() => {
    const onSynced = () => {
      for (const key of SYNC_INVALIDATES) client.invalidateQueries({ queryKey: [key] })
    }
    window.addEventListener('healthlink:sync-done', onSynced)
    return () => window.removeEventListener('healthlink:sync-done', onSynced)
  }, [client])
  return null
}

export function Providers({ children }) {
  return <QueryClientProvider client={qc}><ToastProvider><AuthProvider><BrowserRouter><SyncInvalidator />{children}</BrowserRouter></AuthProvider></ToastProvider></QueryClientProvider>
}
