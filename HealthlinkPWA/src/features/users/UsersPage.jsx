import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { createPortal } from 'react-dom'
import { Users, MoreVertical, KeyRound, Pencil, Power } from 'lucide-react'
import api from '../../services/api'
import { useToast } from '../../components/ui/Toaster'
import { useAuth } from '../../services/auth'
import { roleSlug } from '../../lib/role'
import { PageHeader, Button, Badge, Spinner, Updating } from '../../components/ui/ui'
import { DataTable } from '../../components/tables/DataTable'
import { Modal, Field } from '../../components/modals/Modal'
import { useModal } from '../../components/modals/useModal'
import { inputCls } from '../../lib/form'

const CREATE_ROLES = {
  admin: [
    { slug: 'bhw-head', label: 'BHW Head' },
    { slug: 'rhm-head', label: 'RHM Head' },
    { slug: 'phn', label: 'PHN' },
  ],
  'bhw-head': [{ slug: 'bhw', label: 'BHW' }],
  'rhm-head': [{ slug: 'rhm', label: 'RHM' }],
}

const TITLES = {
  admin: ['Users', 'Create BHW Heads, RHM Heads, and PHNs; manage every account.'],
  'bhw-head': ['BHW Members', 'Create and manage BHW accounts within your barangay.'],
  'rhm-head': ['RHM Members', 'Create RHM accounts within your cluster.'],
}

// Row menu rendered in a portal so table overflow can never clip it.
// Flips upward when there is no room below the button.
function RowMenu({ pos, onClose, children }) {
  if (!pos) return null
  const style = { left: pos.left, ...(pos.up ? { bottom: pos.bottom } : { top: pos.top }) }
  return createPortal(
    <>
      <span className="fixed inset-0 z-40" onClick={onClose} />
      <span className="fixed z-50 w-48 overflow-hidden rounded-xl border border-ld bg-white py-1 shadow-lg" style={style}>
        {children}
      </span>
    </>,
    document.body,
  )
}

const menuPos = (e) => {
  const r = e.currentTarget.getBoundingClientRect()
  const up = r.bottom + 180 > window.innerHeight
  return {
    up,
    left: Math.max(8, Math.min(r.right - 192, window.innerWidth - 200)),
    top: r.bottom + 4,
    bottom: window.innerHeight - r.top + 4,
  }
}

export function UsersPage() {
  const { user } = useAuth()
  const slug = roleSlug(user)
  const qc = useQueryClient()
  const m = useModal()
  const [search, setSearch] = useState('')
  const [roleFilter, setRoleFilter] = useState('')
  const [statusFilter, setStatusFilter] = useState('')
  const [form, setForm] = useState({ name: '', username: '', password: '', role_slug: '', barangay_id: '', purok: '', cluster_id: '' })
  const [menu, setMenu] = useState(null) // { id, pos }
  const [editTarget, setEditTarget] = useState(null)
  const [editForm, setEditForm] = useState({ name: '', username: '', barangay_id: '' })
  const [passTarget, setPassTarget] = useState(null)
  const [passForm, setPassForm] = useState({ password: '', password_confirmation: '' })
  const [confirmTarget, setConfirmTarget] = useState(null)
  const toast = useToast()

  // Write-through cache update so the list renders instantly without
  // depending on the background refetch round-trip.
  const upsertListCache = (updater) => {
    qc.setQueriesData({ queryKey: ['users'] }, (old) => {
      if (!old?.data) return old
      return { ...old, data: updater(old.data), total: old.total };
    })
  }

  const { data: me } = useQuery({ queryKey: ['me'], queryFn: async () => (await api.get('/me')).data.data })
  const { data, isLoading, isFetching, isError, refetch } = useQuery({
    queryKey: ['users', search, roleFilter, statusFilter],
    queryFn: async () => (await api.get('/users', {
      params: {
        search: search || undefined,
        role: roleFilter || undefined,
        status: statusFilter || undefined,
      },
    })).data,
  })
  const { data: barangays } = useQuery({ queryKey: ['barangays'], queryFn: async () => (await api.get('/barangays')).data.data })
  const { data: clusters } = useQuery({ queryKey: ['clusters'], queryFn: async () => (await api.get('/clusters')).data.data })

  const myBarangays = me?.barangays?.length ? me.barangays : (barangays || [])
  const myClusters = me?.clusters?.length ? me.clusters : (clusters || [])
  const creatable = CREATE_ROLES[slug] || []
  const [title, subtitle] = TITLES[slug] || TITLES.admin

  const create = useMutation({
    mutationFn: async (payload) => (await api.post('/users', payload)).data,
    onSuccess: (res) => {
      const created = res?.data
      if (created) upsertListCache((rows) => [created, ...rows.filter((u) => u.id !== created.id)])
      qc.invalidateQueries({ queryKey: ['users'] })
      m.close()
      setForm({ name: '', username: '', password: '', role_slug: '', barangay_id: '', purok: '', cluster_id: '' })
      if (created) toast.success(`Account ${created.username} created.`)
    },
    onError: (e) => toast.error(e.response?.data?.message || 'Failed to create account.'),
  })

  const toggleActive = useMutation({
    mutationFn: async (u) => (await api.put(`/users/${u.id}`, { is_active: !u.is_active })).data,
    onSuccess: (res) => {
      const updated = res?.data
      if (updated) {
        upsertListCache((rows) => rows.map((u) => (u.id === updated.id ? updated : u)))
        toast.success(`Account ${updated.username} ${updated.is_active ? 'activated' : 'deactivated'}.`)
      }
      qc.invalidateQueries({ queryKey: ['users'] })
      setMenu(null)
      setConfirmTarget(null)
    },
    onError: (e) => { toast.error(e.response?.data?.message || 'Action failed.'); setConfirmTarget(null) },
  })

  // The Assigned barangay field renders for BHW Head rows only, and a save
  // puts `barangay_id` on the wire only when the user actually picked a
  // different barangay — a move (contract R1). Every other save sends exactly
  // today's { name, username } payload: hidden-field rows stay byte-identical,
  // and an unchanged assignment falls under the server's no-change rule (R4).
  const barangayMove = () => {
    if (editTarget?.role?.slug !== 'bhw-head') return null
    const seededId = editTarget?.barangays?.[0]?.id ?? ''
    const pickedId = editForm.barangay_id
    if (!pickedId || String(pickedId) === String(seededId)) return null
    return {
      barangayId: Number(pickedId),
      fromName: seededId ? editTarget?.barangays?.[0]?.name || 'the current barangay' : 'Unassigned',
      toName: (barangays || []).find((b) => String(b.id) === String(pickedId))?.name || 'the selected barangay',
    }
  }

  const saveInfo = useMutation({
    mutationFn: async (move) => {
      const payload = { name: editForm.name, username: editForm.username }
      if (move) payload.barangay_id = move.barangayId
      return (await api.put(`/users/${editTarget.id}`, payload)).data
    },
    onSuccess: (res, move) => {
      const updated = res?.data
      if (updated) upsertListCache((rows) => rows.map((u) => (u.id === updated.id ? updated : u)))
      qc.invalidateQueries({ queryKey: ['users'] })
      setEditTarget(null)
      setMenu(null)
      if (updated) {
        toast.success(move
          ? `Account ${updated.username} moved from ${move.fromName} to ${move.toName}.`
          : `Account ${updated.username} updated.`)
      }
    },
    onError: (e) => toast.error(e.response?.data?.message || 'Failed to save changes.'),
  })

  const savePassword = useMutation({
    mutationFn: async () => (await api.put(`/users/${passTarget.id}/password`, passForm)).data,
    onSuccess: (res) => {
      setPassTarget(null)
      setPassForm({ password: '', password_confirmation: '' })
      setMenu(null)
      toast.success(`Password changed for ${res?.data?.username || 'account'}.`)
    },
    onError: (e) => toast.error(e.response?.data?.message || 'Failed to change password.'),
  })

  const openCreate = () => {
    setForm((f) => ({ ...f, role_slug: creatable[0]?.slug || '' }))
    m.openModal()
  }

  // ⋮ menu: an admin manages every account; a BHW Head manages BHWs in its
  // barangay, an RHM Head manages RHMs in its cluster.
  const canManageRow = (r) => {
    if (slug === 'admin') return true
    if (r.role?.slug === 'bhw' && slug === 'bhw-head') return true
    if (r.role?.slug === 'rhm' && slug === 'rhm-head') return true
    return false
  }

  return (
    <div>
      <PageHeader
        title={title}
        subtitle={subtitle}
        crumbs="Home / Users"
        icon={Users}
        actions={creatable.length > 0 && <Button size="sm" onClick={openCreate}>+ New account</Button>}
      />
      <div className="mb-3 flex flex-wrap gap-2">
        <input className={inputCls} placeholder="Search name or username…" value={search} onChange={(e) => setSearch(e.target.value)} style={{ maxWidth: 260 }} />        {slug === 'admin' && (
          <select className={inputCls} style={{ maxWidth: 200 }} value={roleFilter} onChange={(e) => setRoleFilter(e.target.value)}>
            <option value="">All roles</option>
            <option value="bhw-head">BHW Head</option><option value="bhw">BHW</option>
            <option value="rhm-head">RHM Head</option><option value="rhm">RHM</option>
            <option value="phn">PHN</option><option value="admin">Admin</option>
          </select>
        )}
        <select className={inputCls} style={{ maxWidth: 170 }} value={statusFilter} onChange={(e) => setStatusFilter(e.target.value)} aria-label="Status">
          <option value="">All statuses</option>
          <option value="active">Active</option>
          <option value="inactive">Deactivated</option>
        </select>
      </div>
      {!isLoading && <div className="mb-2 flex justify-end"><Updating fetching={isFetching} /></div>}
      <DataTable
        loading={isLoading}
        error={isError}
        onRetry={() => refetch()}
        emptyTitle="No users found"
        columns={[
          { key: 'name', label: 'Name' },
          { key: 'username', label: 'Username', render: (r) => <span className="font-medium text-slate-800">{r.username}</span> },
          { key: 'role', label: 'Role', render: (r) => <Badge tone="teal">{r.role?.name || '—'}</Badge> },
          { key: 'assign', label: 'Assignment', render: (r) => r.barangays?.length
            ? r.barangays.map((b) => `${b.name}${b.pivot?.purok ? ` · ${b.pivot.purok}` : ''}`).join('; ')
            : (r.clusters?.map((c) => c.name).join('; ') || '—') },
          { key: 'is_active', label: 'Status', render: (r) => <Badge tone={r.is_active ? 'green' : 'red'}>{r.is_active ? 'Active' : 'Inactive'}</Badge> },
          {
            key: 'menu', label: '', render: (r) => (
              canManageRow(r) ? (
                <>
                  <button
                    onClick={(e) => setMenu(menu?.id === r.id ? null : { id: r.id, pos: menuPos(e) })}
                    className="rounded-md p-1.5 text-bodytext hover:bg-slate-100 hover:text-primary"
                    aria-label={`Actions for ${r.username}`}
                  >
                    <MoreVertical size={17} />
                  </button>
                  <RowMenu pos={menu?.id === r.id ? menu.pos : null} onClose={() => setMenu(null)}>
                    <button
                      onClick={() => { setEditTarget(r); setEditForm({ name: r.name, username: r.username, barangay_id: r.barangays?.[0]?.id ?? '' }); setMenu(null) }}
                      className="flex w-full items-center gap-2 px-4 py-2.5 text-left text-sm text-slate-700 hover:bg-slate-50"
                    >
                      <Pencil size={15} /> Update information
                    </button>
                    <button
                      onClick={() => { setPassTarget(r); setPassForm({ password: '', password_confirmation: '' }); setMenu(null) }}
                      className="flex w-full items-center gap-2 px-4 py-2.5 text-left text-sm text-slate-700 hover:bg-slate-50"
                    >
                      <KeyRound size={15} /> Change password
                    </button>
                    {r.id !== me?.id && (
                      <button
                        onClick={() => {
                          setMenu(null)
                          if (r.is_active) setConfirmTarget(r)
                          else toggleActive.mutate(r)
                        }}
                        className={`flex w-full items-center gap-2 px-4 py-2.5 text-left text-sm hover:bg-slate-50 ${r.is_active ? 'text-error' : 'text-emerald-700'}`}
                      >
                        <Power size={15} /> {r.is_active ? 'Deactivate' : 'Activate'}
                      </button>
                    )}
                  </RowMenu>
                </>
              ) : null
            ),
          },
        ]}
        rows={data?.data || []}
      />
      <Modal
        open={m.open}
        onClose={m.close}
        title={`New ${creatable.find((c) => c.slug === form.role_slug)?.label || 'User'}`}
        actions={<Button onClick={() => create.mutate({
          name: form.name, username: form.username, password: form.password, role_slug: form.role_slug,
          barangay_id: form.barangay_id || undefined, purok: form.purok || undefined, cluster_id: form.cluster_id || undefined,
        })} disabled={create.isPending}>{create.isPending ? <><Spinner className="text-white" /> Saving…</> : 'Create account'}</Button>}
      >
        <div className="space-y-3">
          <Field label="Role">
            <select className={inputCls} value={form.role_slug} onChange={(e) => setForm({ ...form, role_slug: e.target.value, barangay_id: '', purok: '', cluster_id: '' })}>
              {creatable.map((r) => <option key={r.slug} value={r.slug}>{r.label}</option>)}
            </select>
          </Field>
          <div className="grid grid-cols-2 gap-3">
            <Field label="Full name"><input className={inputCls} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} /></Field>
            <Field label="Username"><input className={inputCls} value={form.username} onChange={(e) => setForm({ ...form, username: e.target.value })} placeholder="letters, numbers, - _" /></Field>
          </div>
          <Field label="Temporary password (min 8 chars)"><input className={inputCls} type="password" value={form.password} onChange={(e) => setForm({ ...form, password: e.target.value })} /></Field>
          {(form.role_slug === 'bhw') && (
            <div className="grid grid-cols-2 gap-3">
              <Field label="Barangay">
                <select className={inputCls} value={form.barangay_id} onChange={(e) => setForm({ ...form, barangay_id: e.target.value })}>
                  <option value="">Select…</option>
                  {myBarangays.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                </select>
              </Field>
              <Field label="Purok"><input className={inputCls} placeholder="e.g. Purok 3" value={form.purok} onChange={(e) => setForm({ ...form, purok: e.target.value })} /></Field>
            </div>
          )}
          {(form.role_slug === 'rhm') && (
            <Field label="Cluster">
              <select className={inputCls} value={form.cluster_id} onChange={(e) => setForm({ ...form, cluster_id: e.target.value })}>
                <option value="">Select…</option>
                {myClusters.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
              </select>
            </Field>
          )}
          {(form.role_slug === 'bhw-head') && (
            <Field label="Base barangay (optional)">
              <select className={inputCls} value={form.barangay_id} onChange={(e) => setForm({ ...form, barangay_id: e.target.value })}>
                <option value="">None</option>
                {(barangays || []).map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
              </select>
            </Field>
          )}
          {(form.role_slug === 'rhm-head') && (
            <Field label="Base cluster (optional)">
              <select className={inputCls} value={form.cluster_id} onChange={(e) => setForm({ ...form, cluster_id: e.target.value })}>
                <option value="">None</option>
                {(clusters || []).map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
              </select>
            </Field>
          )}
        </div>
      </Modal>

      {/* Deactivate confirmation */}
      <Modal
        open={!!confirmTarget}
        onClose={() => setConfirmTarget(null)}
        title={`Deactivate ${confirmTarget?.username || 'account'}?`}
        actions={<>
          <Button variant="outline" onClick={() => setConfirmTarget(null)}>Cancel</Button>
          <Button variant="danger" onClick={() => toggleActive.mutate(confirmTarget)} disabled={toggleActive.isPending}>
            {toggleActive.isPending ? <><Spinner className="text-white" /> Deactivating…</> : 'Deactivate'}
          </Button>
        </>}
      >
        <p className="text-sm text-slate-700">
          <b>{confirmTarget?.name}</b> ({confirmTarget?.role?.name}) will immediately lose access
          and disappear from the active roster. Their submitted records are unaffected.
        </p>
      </Modal>

      {/* Update information */}
      <Modal
        open={!!editTarget}
        onClose={() => setEditTarget(null)}
        title={`Update ${editTarget?.role?.name || 'account'}`}
        actions={<Button onClick={() => saveInfo.mutate(barangayMove())} disabled={saveInfo.isPending}>{saveInfo.isPending ? <><Spinner className="text-white" /> Saving…</> : 'Save changes'}</Button>}
      >
        <div className="space-y-3">
          <Field label="Full name"><input className={inputCls} value={editForm.name} onChange={(e) => setEditForm({ ...editForm, name: e.target.value })} /></Field>
          <Field label="Username"><input className={inputCls} value={editForm.username} onChange={(e) => setEditForm({ ...editForm, username: e.target.value })} placeholder="letters, numbers, - _" /></Field>
          {/* BHW Head rows only (A3). Choosing a barangay is a move, never a
              detach: an empty pivot hands the head every barangay
              (ScopeService), so an assigned head gets no empty option, and
              "Unassigned" appears only to represent a head with none yet. */}
          {(editTarget?.role?.slug === 'bhw-head') && (
            <Field label="Assigned barangay">
              <select className={inputCls} value={editForm.barangay_id} onChange={(e) => setEditForm({ ...editForm, barangay_id: e.target.value })}>
                {!editTarget?.barangays?.[0]?.id && <option value="">Unassigned</option>}
                {(barangays || []).map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
              </select>
            </Field>
          )}
        </div>
      </Modal>

      {/* Change password */}
      <Modal
        open={!!passTarget}
        onClose={() => setPassTarget(null)}
        title={`Change password — ${passTarget?.username || ''}`}
        actions={<Button onClick={() => savePassword.mutate()} disabled={savePassword.isPending}>{savePassword.isPending ? <><Spinner className="text-white" /> Saving…</> : 'Set password'}</Button>}
      >
        <div className="space-y-3">
          <Field label="New password (min 8 chars)"><input className={inputCls} type="password" value={passForm.password} onChange={(e) => setPassForm({ ...passForm, password: e.target.value })} /></Field>
          <Field label="Confirm new password"><input className={inputCls} type="password" value={passForm.password_confirmation} onChange={(e) => setPassForm({ ...passForm, password_confirmation: e.target.value })} /></Field>
        </div>
      </Modal>
    </div>
  )
}
