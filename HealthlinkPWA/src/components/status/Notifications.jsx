import { useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { Bell, CheckCheck, Trash2, X } from 'lucide-react'
import api from '../../services/api'

export function NotificationBell() {
  const [open, setOpen] = useState(false)
  const qc = useQueryClient()
  const nav = useNavigate()

  const { data } = useQuery({
    queryKey: ['notifications'],
    queryFn: async () => (await api.get('/notifications', { params: { per_page: 10 } })).data,
    refetchInterval: 30000,
    retry: false,
  })
  const unread = data?.meta?.unread || 0
  const items = data?.data || []

  const markRead = useMutation({
    mutationFn: async (id) => (await api.post(`/notifications/${id}/read`)).data,
    onSuccess: () => qc.invalidateQueries({ queryKey: ['notifications'] }),
  })
  const markAll = useMutation({
    mutationFn: async () => (await api.post('/notifications/read-all')).data,
    onSuccess: () => qc.invalidateQueries({ queryKey: ['notifications'] }),
  })
  const removeOne = useMutation({
    mutationFn: async (id) => (await api.delete(`/notifications/${id}`)).data,
    onSuccess: () => qc.invalidateQueries({ queryKey: ['notifications'] }),
  })
  const clearRead = useMutation({
    mutationFn: async () => (await api.delete('/notifications/clear-read')).data,
    onSuccess: () => qc.invalidateQueries({ queryKey: ['notifications'] }),
  })

  useEffect(() => {
    if (!open) return
    const close = (e) => { if (e.key === 'Escape') setOpen(false) }
    window.addEventListener('keydown', close)
    return () => window.removeEventListener('keydown', close)
  }, [open ])

  return (
    <span className="relative">
      <button
        onClick={() => setOpen(!open)}
        className="relative rounded-full p-2 text-bodytext hover:bg-lightprimary hover:text-primary"
        aria-label="Notifications"
      >
        <Bell size={19} />
        {unread > 0 && (
          <span className="absolute -right-0.5 -top-0.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-error px-1 text-[10px] font-bold text-white">
            {unread > 9 ? '9+' : unread}
          </span>
        )}
      </button>
      {open && (
        <>
          <span className="fixed inset-0 z-40" onClick={() => setOpen(false)} />
          <div className="absolute right-0 z-50 mt-2 w-80 overflow-hidden rounded-xl border border-ld bg-white shadow-lg">
            <div className="flex items-center justify-between border-b border-ld px-4 py-3">
              <p className="text-sm font-semibold text-slate-900">Notifications{unread > 0 && ` (${unread} new)`}</p>
              <span className="flex items-center gap-2">
                {unread > 0 && (
                  <button onClick={() => markAll.mutate()} className="flex items-center gap-1 text-xs text-primary hover:underline">
                    <CheckCheck size={13} /> Mark all read
                  </button>
                )}
                {items.some((n) => n.read_at) && (
                  <button onClick={() => clearRead.mutate()} className="flex items-center gap-1 text-xs text-bodytext hover:text-error" title="Delete all read notifications">
                    <Trash2 size={13} /> Clear read
                  </button>
                )}
              </span>
            </div>
            <div className="max-h-80 overflow-y-auto">
              {items.length === 0 && <p className="p-5 text-center text-sm text-bodytext">You're all caught up.</p>}
              {items.map((n) => (
                <div key={n.id} className={`flex items-start gap-1 border-b border-ld last:border-0 hover:bg-slate-50 ${!n.read_at ? 'bg-lightprimary/40' : ''}`}>
                  <button
                    onClick={() => { markRead.mutate(n.id); setOpen(false); nav('/submissions') }}
                    className="block w-full px-4 py-3 text-left"
                  >
                    <p className="text-sm font-medium text-slate-800">{n.title}</p>
                    {n.body && <p className="mt-0.5 line-clamp-2 text-xs text-bodytext">{n.body}</p>}
                    <p className="mt-1 text-[11px] text-bodytext">{new Date(n.created_at).toLocaleString()}</p>
                  </button>
                  <button
                    onClick={() => removeOne.mutate(n.id)}
                    className="mr-2 mt-2.5 rounded p-1 text-bodytext hover:bg-lighterror hover:text-error"
                    aria-label="Delete notification"
                    title="Delete"
                  >
                    <X size={14} />
                  </button>
                </div>
              ))}
            </div>
          </div>
        </>
      )}
    </span>
  )
}
