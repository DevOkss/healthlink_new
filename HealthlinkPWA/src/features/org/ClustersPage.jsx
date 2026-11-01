import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Network, Pencil, ArrowRightLeft, Trash2, X } from 'lucide-react'
import api from '../../services/api'
import { PageHeader, Button, Card, Badge, Spinner, Updating } from '../../components/ui/ui'
import { Modal, Field } from '../../components/modals/Modal'
import { useModal } from '../../components/modals/useModal'
import { inputCls } from '../../lib/form'
import { useToast } from '../../components/ui/Toaster'

// Editable/deletable barangay row. Barangays render in two places — inside a
// cluster card and in the Unassigned card — and both must carry the same
// controls, so the row lives here and neither list can drift from the other.
function BarangayRow({ barangay, onEdit, onDelete }) {
  return (
    <li className="flex items-center justify-between gap-2 py-1.5 text-slate-700">
      <span className="min-w-0 truncate">{barangay.name}</span>
      <span className="flex shrink-0 items-center gap-1">
        <button
          type="button"
          onClick={() => onEdit(barangay)}
          title={`Edit ${barangay.name}`}
          aria-label={`Edit ${barangay.name}`}
          className="rounded p-1 text-bodytext hover:text-primary"
        >
          <Pencil size={14} />
        </button>
        <button
          type="button"
          onClick={() => onDelete(barangay)}
          title={`Delete ${barangay.name}`}
          aria-label={`Delete ${barangay.name}`}
          className="rounded p-1 text-bodytext hover:text-error"
        >
          <Trash2 size={14} />
        </button>
      </span>
    </li>
  )
}

// "4 families, 2 submissions" — the counts the server sends alongside a
// 409 has_dependents, so a blocked delete can say exactly what is holding the
// barangay instead of a generic error.
function dependentsSummary({ families = 0, submissions = 0, assignments = 0 } = {}) {
  const parts = []
  if (families) parts.push(`${families} ${families === 1 ? 'household' : 'households'}`)
  if (submissions) parts.push(`${submissions} ${submissions === 1 ? 'submission' : 'submissions'}`)
  if (assignments) parts.push(`${assignments} staff ${assignments === 1 ? 'assignment' : 'assignments'}`)
  return parts.join(', ')
}

export function ClustersPage() {
  const qc = useQueryClient()
  const toast = useToast()
  const editModal = useModal()
  const [editing, setEditing] = useState(null) // cluster object or {new:true}
  const [name, setName] = useState('')
  const [code, setCode] = useState('')
  const [headId, setHeadId] = useState('')
  const [checked, setChecked] = useState([])
  const [search, setSearch] = useState('')
  const [confirming, setConfirming] = useState(null) // {moves:[], removals:[], headChanged}
  const barangayEditModal = useModal()
  const [editingBarangay, setEditingBarangay] = useState(null)
  const [bName, setBName] = useState('')
  const [bCode, setBCode] = useState('')
  const [bCluster, setBCluster] = useState('')
  const [deletingBarangay, setDeletingBarangay] = useState(null)

  const { data: clusters, isLoading, isFetching, isError, refetch } = useQuery({ queryKey: ['clusters'], queryFn: async () => (await api.get('/clusters')).data.data })
  const { data: barangays } = useQuery({ queryKey: ['barangays'], queryFn: async () => (await api.get('/barangays')).data.data })
  const { data: rhmHeads } = useQuery({ queryKey: ['users-rhm-head'], queryFn: async () => (await api.get('/users', { params: { role: 'rhm-head', per_page: 100 } })).data.data })
  const { data: rhms } = useQuery({ queryKey: ['users-rhm'], queryFn: async () => (await api.get('/users', { params: { role: 'rhm', per_page: 100 } })).data.data })

  const refresh = () => {
    qc.invalidateQueries({ queryKey: ['clusters'] }); qc.invalidateQueries({ queryKey: ['barangays'] })
    qc.invalidateQueries({ queryKey: ['users-rhm'] }); qc.invalidateQueries({ queryKey: ['users-rhm-head'] })
  }

  const openEdit = (cluster) => {
    if (cluster?.id) {
      setEditing(cluster)
      setName(cluster.name)
      setCode(cluster.code || '')
      setHeadId(cluster.head_user_id ? String(cluster.head_user_id) : '')
      setChecked((cluster.barangays || []).map((b) => b.id))
    } else {
      setEditing({ new: true })
      setName('')
      setCode('')
      setHeadId('')
      setChecked([])
    }
    setSearch('')
    setConfirming(null)
    editModal.openModal()
  }

  const createCluster = useMutation({
    mutationFn: async () => (await api.post('/clusters', { name, code: code || undefined })).data.data,
    onSuccess: (cluster) => afterSave(cluster.id),
  })
  const updateCluster = useMutation({
    mutationFn: async () => (await api.put(`/clusters/${editing.id}`, { name, code: code || null })).data,
    onSuccess: () => afterSave(editing.id),
  })
  const setMembers = useMutation({
    mutationFn: async (clusterId) => (await api.put(`/clusters/${clusterId}/barangays`, { barangay_ids: checked })).data,
  })
  const assignHead = useMutation({
    mutationFn: async (clusterId) => (await api.post('/assign-cluster-head', { cluster_id: clusterId, user_id: +headId })).data,
  })
  const assignCluster = useMutation({
    mutationFn: async ({ user_id, cluster_id }) => (await api.post('/assign-user-cluster', { user_id, cluster_id })).data,
    onSuccess: (res) => {
      refresh()
      const from = res.moved_from || []
      const names = from.map((id) => (clusters || []).find((c) => c.id === id)?.name).filter(Boolean)
      toast.success(names.length
        ? `Moved to this cluster (was ${names.join(', ')}).`
        : 'Account assigned to cluster.')
    },
    onError: (e) => toast.error(e.response?.data?.message || 'Assignment failed.'),
  })

  // Detaching an RHM Head releases their headship too (server side), so the
  // cluster goes back to Unassigned and becomes available to someone else.
  const removeStaff = useMutation({
    mutationFn: async ({ user_id }) => (await api.post('/assign-user-cluster', { user_id, cluster_id: null })).data,
    onSuccess: (_r, v) => { refresh(); toast.success(`${v.name} removed from this cluster.`) },
    onError: (e) => toast.error(e.response?.data?.message || 'Could not remove.'),
  })

  const openBarangayEdit = (barangay) => {
    setEditingBarangay(barangay)
    setBName(barangay.name)
    setBCode(barangay.code || '')
    setBCluster(barangay.cluster_id ? String(barangay.cluster_id) : '')
    barangayEditModal.openModal()
  }

  const openBarangayDelete = (barangay) => setDeletingBarangay(barangay)

  // Sends only the editable fields; null clears code / unassigns the cluster.
  const updateBarangay = useMutation({
    mutationFn: async ({ id, name, code, cluster_id }) => (await api.put(`/barangays/${id}`, { name, code, cluster_id })).data,
    onSuccess: (_r, v) => {
      refresh()
      barangayEditModal.close()
      toast.success(`${v.name} saved.`)
    },
    onError: (e) => {
      const data = e.response?.data
      toast.error(data?.errors?.code?.[0] || data?.message || 'Could not save the barangay.')
    },
  })

  const saveBarangay = () => {
    updateBarangay.mutate({
      id: editingBarangay.id,
      name: bName.trim(),
      code: bCode.trim() || null,
      cluster_id: bCluster ? Number(bCluster) : null,
    })
  }

  // A 409 has_dependents is a protective outcome, not a failure: nothing was
  // deleted and the row stays. The server's reason (with the blocking counts)
  // is shown as information, not as an error.
  const deleteBarangay = useMutation({
    mutationFn: async (barangay) => (await api.delete(`/barangays/${barangay.id}`)).data,
    onSuccess: (_r, barangay) => {
      refresh()
      setDeletingBarangay(null)
      toast.success(`${barangay.name} deleted.`)
    },
    onError: (e, barangay) => {
      setDeletingBarangay(null)
      const data = e.response?.data
      if (data?.code === 'has_dependents') {
        const counts = dependentsSummary(data.dependents)
        toast.info(counts ? `${data.message} (${counts})` : data.message)
        return
      }
      toast.error(data?.message || `Could not delete ${barangay.name}.`)
    },
  })

  const afterSave = async (clusterId) => {
    try {
      await setMembers.mutateAsync(clusterId)
      if (headId) await assignHead.mutateAsync(clusterId)
      refresh()
      editModal.close()
      setConfirming(null)
      toast.success(editing?.new ? 'Cluster created.' : 'Cluster saved.')
    } catch (e) {
      toast.error(e.response?.data?.message || 'Failed to save cluster.')
    }
  }
  const saving = createCluster.isPending || updateCluster.isPending || setMembers.isPending || assignHead.isPending

  const attemptSave = () => {
    const byId = Object.fromEntries((barangays || []).map((b) => [b.id, b]))
    const currentIds = editing?.new ? [] : (editing?.barangays || []).map((b) => b.id)
    const moves = checked
      .filter((id) => byId[id]?.cluster_id && byId[id].cluster_id !== editing?.id)
      .map((id) => ({ barangay: byId[id], from: (clusters || []).find((c) => c.id === byId[id].cluster_id)?.name || 'another cluster' }))
    const removals = currentIds.filter((id) => !checked.includes(id)).map((id) => byId[id]).filter(Boolean)
    const headChanged = String(editing?.head_user_id || '') !== (headId || '')
    if ((moves.length > 0 || removals.length > 0) && !confirming) {
      setConfirming({ moves, removals, headChanged })
      return
    }
    if (editing?.new) createCluster.mutate()
    else updateCluster.mutate()
  }

  const [assignSel, setAssignSel] = useState({})
  const [moveConfirm, setMoveConfirm] = useState(null) // { user, cluster, from }
  const filtered = (barangays || []).filter((b) => b.name.toLowerCase().includes(search.toLowerCase()))
  const unassigned = (barangays || []).filter((b) => !b.cluster_id)
  const toggle = (id) => setChecked((c) => (c.includes(id) ? c.filter((x) => x !== id) : [...c, id]))

  // RHM Heads lead exactly one cluster and each cluster has exactly one RHM
  // Head — one to one. Options that would displace an incumbent are disabled;
  // ones that would move a head from another cluster stay selectable but say so.
  // These run on every render, not only while the manager modal is open —
  // JSX children are evaluated before Modal can return null — so `editing`
  // is still null on first paint and every helper has to tolerate it.
  const clusterOf = (u, exceptId) => (u?.clusters || []).find((cl) => cl.id !== exceptId)
  const onThisCluster = (c, u) => (c?.users || []).some((x) => x.id === u.id)
  const clusterHead = (c) => c?.head || (c?.users || []).find((u) => u.role?.slug === 'rhm-head') || null
  const takenByOther = (c, u) => {
    const inc = clusterHead(c)
    return inc && inc.id !== u.id ? inc : null
  }

  return (
    <div>
      <PageHeader
        title="Clusters & Barangays"
        subtitle="Create clusters, tick barangays to assign them, designate an RHM Head per cluster, and edit or delete a barangay from its row."
        crumbs="Home / Clusters"
        icon={Network}
        actions={<Button size="sm" onClick={() => openEdit(null)}>+ New cluster</Button>}
      />
      {isLoading && <p className="flex items-center gap-2 text-sm text-bodytext"><Spinner /> Loading clusters…</p>}
      {!isLoading && isError && (
        <div className="rounded-xl border border-ld bg-white p-10 text-center">
          <p className="font-medium text-slate-800">Could not load clusters</p>
          <p className="mx-auto mt-1 max-w-sm text-sm text-bodytext">
            {!navigator.onLine ? 'You appear to be offline. Reconnect and try again.' : 'The server could not be reached.'}
          </p>
          <Button size="sm" className="mx-auto mt-4" onClick={() => refetch()}>Try again</Button>
        </div>
      )}
      {!isLoading && !isError && <div className="mb-2 flex justify-end"><Updating fetching={isFetching} /></div>}
      {!isLoading && !isError && (
      <div className="grid gap-6 md:grid-cols-2">
        {(clusters || []).map((c) => (
          <Card key={c.id}>
            <div className="flex items-start justify-between gap-2">
              <div>
                <h3 className="font-semibold">{c.name} <span className="text-xs font-normal text-bodytext">{c.code}</span></h3>
                <p className="mt-0.5 flex flex-wrap items-center gap-1.5 text-xs text-bodytext">
                  Head:{' '}
                  {(() => {
                    // head_user_id is the designated leader; an RHM Head assigned
                    // to the cluster is the same thing in practice, so fall back
                    // to them rather than claiming the cluster is unstaffed
                    // while their name sits in Assigned staff right below.
                    const designated = c.head
                    const assigned = (c.users || []).find((u) => u.role?.slug === 'rhm-head')
                    if (designated) return <Badge tone="teal">{designated.name}</Badge>
                    if (assigned) return <Badge tone="teal">{assigned.name} <span className="font-normal">(RHM Head)</span></Badge>
                    return <Badge tone="slate">Unassigned</Badge>
                  })()}
                </p>
              </div>
              <span className="flex items-center gap-2">
                <Badge tone="blue">{c.barangays?.length || 0} barangays</Badge>
                <button onClick={() => openEdit(c)} className="rounded-md border border-ld p-1.5 text-bodytext hover:border-primary hover:text-primary" aria-label={`Manage ${c.name}`}>
                  <Pencil size={14} />
                </button>
              </span>
            </div>
            <ul className="mt-3 divide-y divide-slate-100 text-sm">
              {(c.barangays || []).map((b) => <BarangayRow key={b.id} barangay={b} onEdit={openBarangayEdit} onDelete={openBarangayDelete} />)}
            </ul>
            {(c.users || []).length > 0 && (
              <div className="mt-3 rounded-lg bg-slate-50 px-3 py-2">
                <p className="text-xs font-semibold text-slate-700">Assigned staff</p>
                <div className="mt-1 flex flex-wrap gap-1.5">
                  {c.users.map((u) => (
                    <span key={u.id} className="inline-flex items-center gap-1">
                      <Badge tone={u.role?.slug === 'rhm-head' ? 'teal' : 'blue'}>
                        {u.name} <span className="font-normal">({u.role?.slug === 'rhm-head' ? 'RHM Head' : 'RHM'})</span>
                      </Badge>
                      <button
                        onClick={() => removeStaff.mutate({ user_id: u.id, cluster_id: c.id, name: u.name })}
                        title={`Remove ${u.name} from ${c.name}`}
                        aria-label={`Remove ${u.name} from ${c.name}`}
                        className="rounded p-0.5 text-bodytext hover:text-error"
                      >
                        <X size={12} />
                      </button>
                    </span>
                  ))}
                </div>
              </div>
            )}
            <div className="mt-3 flex gap-2">
              <select
                className={inputCls}
                value={assignSel[c.id]?.user_id || ''}
                onChange={(e) => setAssignSel({ ...assignSel, [c.id]: { ...(assignSel[c.id] || {}), user_id: e.target.value } })}
                aria-label={`Assign RHM or RHM Head to ${c.name}`}
              >
                <option value="">Assign RHM/RHM Head…</option>
                <optgroup label="RHM Heads">
                  {(rhmHeads || []).map((u) => {
                    const inc = takenByOther(c, u)
                    const here = onThisCluster(c, u)
                    const label = here ? `${u.username} — already here`
                      : inc ? `${u.username} — ${inc.username} holds this cluster`
                        : `${u.username}${clusterOf(u, c.id) ? ` (currently ${clusterOf(u, c.id).name})` : ''}`
                    return <option key={u.id} value={u.id} disabled={here || !!inc}>{label}</option>
                  })}
                </optgroup>
                <optgroup label="RHMs">
                  {(rhms || []).map((u) => (
                    <option key={u.id} value={u.id} disabled={onThisCluster(c, u)}>
                      {onThisCluster(c, u) ? `${u.username} — already here` : u.username}
                    </option>
                  ))}
                </optgroup>
              </select>
              <Button
                size="sm"
                disabled={!assignSel[c.id]?.user_id || assignCluster.isPending}
                onClick={() => {
                  const u = [...(rhmHeads || []), ...(rhms || [])].find((x) => String(x.id) === String(assignSel[c.id].user_id))
                  const from = u?.role?.slug === 'rhm-head' ? clusterOf(u, c.id) : null
                  // An RHM Head already leading another cluster is moved, not copied.
                  if (from) { setMoveConfirm({ user: u, cluster: c, from }); return }
                  assignCluster.mutate({ user_id: assignSel[c.id].user_id, cluster_id: c.id })
                }}
              >
                {assignCluster.isPending ? <Spinner className="text-white" /> : 'Assign'}
              </Button>
            </div>
          </Card>
        ))}
        {unassigned.length > 0 && (
          <Card className="!border-dashed">
            <h3 className="font-semibold">Unassigned barangays <Badge tone="amber">{unassigned.length}</Badge></h3>
            <ul className="mt-3 divide-y divide-slate-100 text-sm">
              {unassigned.map((b) => <BarangayRow key={b.id} barangay={b} onEdit={openBarangayEdit} onDelete={openBarangayDelete} />)}
            </ul>
            <p className="mt-2 text-xs text-bodytext">Tick them inside a cluster's manager to assign.</p>
          </Card>
        )}
      </div>
      )}

      {/* Cluster manager */}
      <Modal
        open={editModal.open}
        onClose={() => { editModal.close(); setConfirming(null) }}
        title={editing?.new ? 'New cluster' : `Manage ${editing?.name || ''}`}
        actions={!confirming && (
          <Button onClick={attemptSave} disabled={saving || !name.trim()}>
            {saving ? <><Spinner className="text-white" /> Saving…</> : editing?.new ? 'Create cluster' : 'Save changes'}
          </Button>
        )}
      >
        {confirming ? (
          <div className="space-y-3">
            <p className="flex items-center gap-2 rounded-lg bg-lightwarning p-3 text-sm text-amber-800">
              <ArrowRightLeft size={16} /> Please confirm these moves:
            </p>
            {confirming.moves.length > 0 && (
              <ul className="list-disc space-y-1 pl-5 text-sm">
                {confirming.moves.map((m) => (
                  <li key={m.barangay.id}><b>{m.barangay.name}</b> moves from {m.from} to <b>{name}</b></li>
                ))}
              </ul>
            )}
            {confirming.removals.length > 0 && (
              <ul className="list-disc space-y-1 pl-5 text-sm">
                {confirming.removals.map((b) => (
                  <li key={b.id}><b>{b.name}</b> will become <b>unassigned</b></li>
                ))}
              </ul>
            )}
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setConfirming(null)}>Back</Button>
              <Button onClick={() => (editing?.new ? createCluster.mutate() : updateCluster.mutate())} disabled={saving}>
                {saving ? <><Spinner className="text-white" /> Saving…</> : 'Confirm & save'}
              </Button>
            </div>
          </div>
        ) : (
          <div className="space-y-3">
            <div className="grid grid-cols-2 gap-3">
              <Field label="Cluster name"><input className={inputCls} value={name} onChange={(e) => setName(e.target.value)} placeholder="e.g. Cluster 11" /></Field>
              <Field label="Code"><input className={inputCls} value={code} onChange={(e) => setCode(e.target.value)} placeholder="e.g. C11" /></Field>
            </div>
            <Field label="Cluster head (RHM Head)">
              <select className={inputCls} value={headId} onChange={(e) => setHeadId(e.target.value)}>
                <option value="">None</option>
                {(rhmHeads || []).map((u) => {
                  const here = onThisCluster(editing, u)
                  const elsewhere = clusterOf(u, editing?.id)
                  // One RHM Head per cluster: anyone already leading a
                  // different cluster cannot be chosen here.
                  const blocked = !here && elsewhere
                  return (
                    <option key={u.id} value={u.id} disabled={blocked}>
                      {u.username}
                      {here ? ' — already here' : elsewhere ? ` — leads ${elsewhere.name}, remove them first` : ''}
                    </option>
                  )
                })}
              </select>
              <p className="mt-1 text-xs text-bodytext">One RHM Head per cluster. Choosing one here moves them off their current cluster.</p>
            </Field>
            <Field label={`Barangays in this cluster (${checked.length} selected)`}>
              <input className={inputCls} placeholder="Filter barangays…" value={search} onChange={(e) => setSearch(e.target.value)} />
            </Field>
            <div className="max-h-64 space-y-1 overflow-y-auto rounded-lg border border-ld p-2">
              {filtered.map((b) => {
                const isChecked = checked.includes(b.id)
                const elsewhere = b.cluster_id && b.cluster_id !== editing?.id
                const home = (clusters || []).find((c) => c.id === b.cluster_id)
                return (
                  <label key={b.id} className={`flex cursor-pointer items-center gap-2.5 rounded-md px-2.5 py-2 text-sm hover:bg-slate-50 ${isChecked ? 'bg-lightprimary/50' : ''}`}>
                    <input type="checkbox" checked={isChecked} onChange={() => toggle(b.id)} className="h-4 w-4 accent-teal-700" />
                    <span className="flex-1">{b.name}</span>
                    {!b.cluster_id && <Badge tone="amber">Unassigned</Badge>}
                    {elsewhere && <Badge tone="slate">{home?.name || 'Other cluster'}</Badge>}
                    {b.cluster_id === editing?.id && <Badge tone="teal">This cluster</Badge>}
                  </label>
                )
              })}
              {filtered.length === 0 && <p className="p-3 text-center text-sm text-bodytext">No barangays match.</p>}
            </div>
            <p className="text-xs text-bodytext">Ticking a barangay from another cluster counts as a transfer and will ask for confirmation.</p>
          </div>
        )}
      </Modal>
      {/* Moving an RHM Head: one cluster each, so this replaces, not adds. */}
      <Modal
        open={!!moveConfirm}
        onClose={() => setMoveConfirm(null)}
        title="Move this RHM Head?"
        actions={
          <>
            <Button variant="outline" onClick={() => setMoveConfirm(null)} disabled={assignCluster.isPending}>Cancel</Button>
            <Button onClick={() => {
              assignCluster.mutate(
                { user_id: moveConfirm.user.id, cluster_id: moveConfirm.cluster.id },
                { onSettled: () => setMoveConfirm(null) },
              )
            }} disabled={assignCluster.isPending}>
              {assignCluster.isPending ? <><Spinner className="text-white" /> Moving…</> : 'Move to this cluster'}
            </Button>
          </>
        }
      >
        {moveConfirm && (
          <div className="space-y-2 text-sm text-slate-700">
            <p>
              <b>{moveConfirm.user.name}</b> ({moveConfirm.user.username}) currently leads{' '}
              <b>{moveConfirm.from.name}</b>. An RHM Head leads one cluster only.
            </p>
            <p className="text-xs text-bodytext">
              They will move to <b>{moveConfirm.cluster.name}</b> and lose access to {moveConfirm.from.name}.
            </p>
          </div>
        )}
      </Modal>
      {/* Edit one barangay: name, code and cluster. */}
      <Modal
        open={barangayEditModal.open}
        onClose={barangayEditModal.close}
        title={editingBarangay ? `Edit ${editingBarangay.name}` : 'Edit barangay'}
        actions={
          <Button onClick={saveBarangay} disabled={updateBarangay.isPending || !bName.trim()}>
            {updateBarangay.isPending ? <><Spinner className="text-white" /> Saving…</> : 'Save changes'}
          </Button>
        }
      >
        <div className="space-y-3">
          <div className="grid grid-cols-2 gap-3">
            <Field label="Barangay name"><input className={inputCls} value={bName} onChange={(e) => setBName(e.target.value)} placeholder="e.g. Sta. Cruz" /></Field>
            <Field label="Code"><input className={inputCls} value={bCode} onChange={(e) => setBCode(e.target.value)} placeholder="e.g. BRG-003" /></Field>
          </div>
          <Field label="Cluster">
            <select className={inputCls} value={bCluster} onChange={(e) => setBCluster(e.target.value)}>
              <option value="">No cluster (unassigned)</option>
              {(clusters || []).map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
            </select>
          </Field>
        </div>
      </Modal>
      {/* Deleting is two-step: the row's Trash2 only opens this confirmation;
          the delete itself happens only from this dialog, never on one click. */}
      <Modal
        open={!!deletingBarangay}
        onClose={() => setDeletingBarangay(null)}
        title={deletingBarangay ? `Delete ${deletingBarangay.name}?` : 'Delete barangay'}
        actions={
          <>
            <Button variant="outline" onClick={() => setDeletingBarangay(null)} disabled={deleteBarangay.isPending}>Cancel</Button>
            <Button variant="danger" onClick={() => deleteBarangay.mutate(deletingBarangay)} disabled={deleteBarangay.isPending}>
              {deleteBarangay.isPending ? <><Spinner className="text-white" /> Deleting…</> : 'Delete barangay'}
            </Button>
          </>
        }
      >
        {deletingBarangay && (
          <div className="space-y-2 text-sm text-slate-700">
            <p>
              <b>{deletingBarangay.name}</b>{deletingBarangay.code ? ` (${deletingBarangay.code})` : ''} will be
              removed from the barangay list. This cannot be undone.
            </p>
            <p className="text-xs text-bodytext">
              Barangays that still hold families, submissions or assigned staff are protected — the server
              refuses to delete them, and nothing is removed.
            </p>
          </div>
        )}
      </Modal>
    </div>
  )
}
