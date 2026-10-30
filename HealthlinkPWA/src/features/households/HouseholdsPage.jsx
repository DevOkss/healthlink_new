import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { useMemo, useState } from 'react'
import { Home, Send, BadgeCheck, Eye } from 'lucide-react'
import api from '../../services/api'
import { PageHeader, Button, Card, Badge, Spinner, Updating } from '../../components/ui/ui'
import { DataTable } from '../../components/tables/DataTable'
import { Modal } from '../../components/modals/Modal'
import { useModal } from '../../components/modals/useModal'
import { inputCls } from '../../lib/form'
import { formatDate } from '../../lib/format'
import { SyncBadge } from '../../components/status/SyncBadge'
import { ExportButton } from '../../components/reports/ExportButton'
import { useToast } from '../../components/ui/Toaster'

// The hand-off that pushes a batch into the chain (action=submit). When the
// next-desk guard refuses it (422), the batch already exists on the server —
// either the resumed one or the draft store() just created — so the error is
// marked for onError to append the draft-saved guidance (T4b/F1c; the backend
// message itself is shown verbatim, append-only). A store() refusal
// (received-gate 422) happens before any batch exists and gets no hint.
async function submitTransition(id, remarks) {
  try {
    return await api.post(`/submissions/${id}/transition`, { action: 'submit', remarks })
  } catch (e) {
    e.transitionRefused = true
    throw e
  }
}

// Households browse + submit staging (BHW).
// - Tab 1 "Official": households in PHN-received submissions (read-only).
// - Tab 2 "Ready to submit": synced working households, submittable as a
//   whole or per family. Field collection lives on Data Collection.
export function HouseholdsPage() {
  const qc = useQueryClient()
  const toast = useToast()
  const [tab, setTab] = useState('ready')
  const [year, setYear] = useState(new Date().getFullYear())
  const [hhSearch, setHhSearch] = useState('')
  const [armAll, setArmAll] = useState(false)
  const detailModal = useModal()
  const [detail, setDetail] = useState(null) // { family, households, official }
  // Full family (head + all members) for the detail modal.
  const { data: detailFam, isLoading: detailLoading } = useQuery({
    queryKey: ['family', detail?.family?.id],
    queryFn: async () => (await api.get(`/families/${detail.family.id}`)).data.data,
    enabled: detailModal.open && !!detail?.family?.id,
  })
  const setFamHead = useMutation({
    mutationFn: async (head_member_id) => (await api.put(`/families/${detail.family.id}`, { head_member_id })).data,
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['family', detail?.family?.id] })
      toast.success('Family head set.')
    },
    onError: (e) => toast.error(e.response?.data?.message || 'Failed to set head.'),
  })
  const dfMembers = (detailFam?.households || []).flatMap((h) => h.members || [])
  // Headship is the member's is_head flag (one per family); relationship is free text.
  const dfHead = dfMembers.find((x) => x.is_head)
  const yearOptions = [new Date().getFullYear() + 1, new Date().getFullYear(), new Date().getFullYear() - 1, new Date().getFullYear() - 2]

  const baseParams = {
    calendar_year: year || undefined,
    search: hhSearch || undefined,
    per_page: 500,
  }
  const { data: official, isLoading: offLoading, isFetching: offFetching, isError: offError, refetch: refetchOff } = useQuery({
    queryKey: ['households-official', year, hhSearch],
    queryFn: async () => (await api.get('/households', { params: { ...baseParams, official: 1 } })).data.data,
    enabled: tab === 'official',
  })
  const { data: ready, isLoading: readyLoading, isFetching: readyFetching, isError: readyError, refetch: refetchReady } = useQuery({
    queryKey: ['households-ready', year, hhSearch],
    queryFn: async () => (await api.get('/households', { params: { ...baseParams, submittable: 1 } })).data.data,
    enabled: tab === 'ready',
  })

  const readyByFamily = useMemo(() => {
    const groups = new Map()
    for (const h of (ready || [])) {
      const fid = h.family_id
      if (!groups.has(fid)) groups.set(fid, { family: h.family, households: [] })
      groups.get(fid).households.push(h)
    }
    return [...groups.values()]
  }, [ready])

  const itemsFor = (households) => {
    const items = []
    for (const h of households) {
      items.push({ record_type: 'household', record_id: h.id })
      for (const x of (h.members || [])) items.push({ record_type: 'member', record_id: x.id })
    }
    return items
  }

  const submitMutation = useMutation({
    mutationFn: async ({ label, households: hhs }) => {
      const barangay = hhs[0]?.family?.barangay_id
      if (!barangay) throw new Error('Missing barangay for submission.')
      const items = itemsFor(hhs)

      // If these records are already sitting in one of my returned/rejected
      // submissions, resubmit THAT instead of creating a second row. The
      // corrections were applied to the same records in place, so the
      // existing submission_items already point at the updated data — a new
      // submission would just duplicate it and leave the rejected one stranded.
      // 'draft' too (T4b/F1a): a submit refused by the next-desk guard leaves
      // the just-created draft saved, and a retry that creates again would
      // mint a duplicate batch once the desk is staffed — resume it instead.
      const open = (await api.get('/submissions', {
        params: { status: 'returned,rejected,draft', per_page: 200 },
      })).data.data || []
      const ids = new Set(hhs.map((h) => h.id))
      const existing = open.find((s) => (s.items || []).some((i) => i.record_type === 'household' && ids.has(i.record_id)))
      if (existing) {
        await submitTransition(existing.id, 'Updated after review.')
        return { label, count: items.length, resubmitted: true }
      }

      const hasMembers = items.some((i) => i.record_type === 'member')
      const sub = (await api.post('/submissions', {
        barangay_id: barangay, calendar_year: +year || new Date().getFullYear(),
        submission_type: hasMembers ? 'mixed' : 'household', items,
      })).data.data
      await submitTransition(sub.id)
      return { label, count: items.length, resubmitted: false }
    },
    onSuccess: ({ label, count, resubmitted }) => {
      qc.invalidateQueries({ queryKey: ['households-ready'] })
      qc.invalidateQueries({ queryKey: ['submissions'] })
      qc.invalidateQueries({ queryKey: ['dashboard'] })
      setArmAll(false)
      toast.success(resubmitted
        ? `${label} resubmitted (${count} records) — back with the BHW Head.`
        : `${label} submitted (${count} records) — sent to BHW Head.`)
    },
    onError: (e) => {
      setArmAll(false)
      const msg = e.response?.data?.message || e.message || 'Submit failed.'
      // Longer duration (T4b/F2): these refusals block the workflow and carry
      // guidance worth reading — every other toast keeps the 4.5s default.
      toast.error(
        e.transitionRefused
          ? `${msg} Your draft is saved — you can submit it from Submissions once the account exists.`
          : msg,
        8000,
      )
    },
  })

  const submitAll = () => {
    if (!armAll) {
      setArmAll(true)
      setTimeout(() => setArmAll(false), 4000)
      return
    }
    // One submission per barangay (submissions are barangay-scoped).
    const byBarangay = new Map()
    for (const h of (ready || [])) {
      const bid = h.family?.barangay_id
      if (!bid) continue
      if (!byBarangay.has(bid)) byBarangay.set(bid, [])
      byBarangay.get(bid).push(h)
    }
    if (byBarangay.size === 0) { toast.info('Nothing ready to submit.'); return }
    ;(async () => {
      let n = 0
      for (const hhs of byBarangay.values()) {
        try {
          await submitMutation.mutateAsync({ label: 'Bulk submission', households: hhs })
          n++
        } catch { /* per-batch error already toasted */ }
      }
      if (n > 1) toast.success(`${n} submissions sent to BHW Head.`)
    })()
  }

  return (
    <div>
      <PageHeader
        title="Households"
        subtitle="Official PHN-received records, and working records ready to submit."
        icon={Home}
        crumbs="Home / Households"
        actions={<span className="flex flex-wrap items-center gap-2"><SyncBadge /><ExportButton report="household" params={{ calendar_year: year || undefined }} label="Survey" /><ExportButton report="masterlist" params={{ calendar_year: year || undefined }} label="Masterlist" /></span>}
      />
      <Card><div className="flex flex-wrap gap-2 text-sm">
        <select className={inputCls} style={{ maxWidth: 140 }} value={year} onChange={(e) => setYear(e.target.value)} aria-label="Calendar year">
          <option value="">All years</option>
          {yearOptions.map((y) => <option key={y} value={y}>{y}</option>)}
        </select>
        <input className={inputCls} style={{ maxWidth: 260 }} placeholder="Search household no. or name…" value={hhSearch} onChange={(e) => setHhSearch(e.target.value)} aria-label="Search household" />
      </div></Card>

      <div className="mt-3 flex gap-2">
        {[
          { key: 'official', label: 'Official (PHN-received)' },
          { key: 'ready', label: 'Ready to submit' },
        ].map((t) => (
          <button
            key={t.key}
            onClick={() => setTab(t.key)}
            className={`rounded-lg px-4 py-2 text-sm font-medium ${tab === t.key ? 'bg-primary text-white' : 'border border-ld bg-white text-bodytext hover:text-primary'}`}
          >
            {t.label}
          </button>
        ))}
        <span className="ml-auto"><Updating fetching={tab === 'official' ? (!offLoading && offFetching) : (!readyLoading && readyFetching)} /></span>
      </div>

      {tab === 'official' && (
        <div className="mt-3">
          <DataTable
            loading={offLoading} error={offError} onRetry={() => refetchOff()}
            emptyTitle="No PHN-received households yet"
            columns={[
              { key: 'household_no', label: 'No.' }, { key: 'household_name', label: 'Household' },
              { key: 'family', label: 'Family', render: (r) => r.family?.family_name || '—' },
              { key: 'barangay', label: 'Barangay', render: (r) => r.family?.barangay?.name || '—' },
              { key: 'members', label: 'Members', render: (r) => r.members?.length || 0 },
              { key: 'official', label: '', render: () => <Badge tone="green"><BadgeCheck size={12} /> Official</Badge> },
              {
                key: 'view', label: '', render: (r) => (
                  <button
                    onClick={() => { setDetail({ family: r.family, households: [r], official: true }); detailModal.openModal() }}
                    className="flex items-center gap-1 rounded border px-2 py-0.5 text-xs hover:border-primary hover:text-primary"
                  >
                    <Eye size={13} /> View
                  </button>
                ),
              },
            ]}
            rows={official || []}
          />
          <p className="mt-2 text-xs text-bodytext">These records are downloaded with your offline copy for field reference.</p>
        </div>
      )}

      {tab === 'ready' && (
        <div className="mt-3">
          <div className="mb-3 flex items-center justify-between gap-2">
            <p className="text-sm text-bodytext">{readyByFamily.length} famil{readyByFamily.length === 1 ? 'y' : 'ies'} with records ready to submit</p>
            <Button size="sm" disabled={submitMutation.isPending || readyByFamily.length === 0} onClick={submitAll}>
              {submitMutation.isPending ? <><Spinner className="text-white" /> Submitting…</> : armAll ? 'Tap again to confirm submit-all' : <><Send size={14} /> Submit all</>}
            </Button>
          </div>
          {readyLoading && <p className="flex items-center gap-2 rounded-xl border border-ld bg-white p-10 text-sm text-bodytext"><Spinner /> Loading ready records…</p>}
          {!readyLoading && readyError && (
            <div className="rounded-xl border border-ld bg-white p-10 text-center">
              <p className="font-medium text-slate-800">Could not load ready records</p>
              <Button size="sm" className="mx-auto mt-4" onClick={() => refetchReady()}>Try again</Button>
            </div>
          )}
          {!readyLoading && !readyError && readyByFamily.length === 0 && (
            <div className="rounded-xl border border-dashed border-ld bg-white p-10 text-center text-sm text-bodytext">
              Nothing ready to submit. Collect records on the Data Collection page — they appear here once synced.
            </div>
          )}
          {readyByFamily.map((g) => (
            <Card
              key={g.family?.id || g.households[0]?.id}
              className="mb-3 cursor-pointer transition-shadow hover:shadow-md"
              onClick={() => { setDetail({ family: g.family, households: g.households, official: false }); detailModal.openModal() }}
            >
              <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                  <h3 className="font-semibold">{g.family?.family_name || 'Family'} <span className="text-xs font-normal text-bodytext">{g.family?.purok}</span></h3>
                  <p className="text-xs text-bodytext">
                    {g.households.length} household{g.households.length === 1 ? '' : 's'} · {g.households.reduce((n, h) => n + (h.members?.length || 0), 0)} members
                  </p>
                </div>
                <span onClick={(e) => e.stopPropagation()}>
                  <Button
                    size="sm" variant="outline" disabled={submitMutation.isPending}
                    onClick={() => submitMutation.mutate({ label: g.family?.family_name || 'Family', households: g.households })}
                  >
                    {submitMutation.isPending ? <Spinner /> : <Send size={14} />} Submit family
                  </Button>
                </span>
              </div>
              <ul className="mt-2 divide-y divide-slate-100 text-sm">
                {g.households.map((h) => (
                  <li key={h.id} className="py-1.5 text-slate-700">
                    <b>{h.household_name}</b> <span className="text-bodytext">({h.household_no})</span>
                    <span className="text-bodytext"> · {(h.members || []).map((x) => `${x.first_name} ${x.last_name}`).join(', ') || 'no members'}{h.is_4ps ? ' · 4Ps' : ''}</span>
                  </li>
                ))}
              </ul>
            </Card>
          ))}
        </div>
      )}

      {/* Record details — submitted or not */}
      <Modal open={detailModal.open} onClose={() => { detailModal.close(); setDetail(null) }} title={detail?.family?.family_name || 'Record details'}>
        {!detail ? <p className="text-sm text-bodytext">Loading…</p> : (
          <div className="space-y-4">
            <p className="flex flex-wrap items-center gap-2">
              {detail.official
                ? <Badge tone="green"><BadgeCheck size={12} /> Official · PHN-received</Badge>
                : <Badge tone="amber">Ready to submit</Badge>}
              {dfHead && (
                <Badge tone="teal">Head: {`${dfHead.first_name} ${dfHead.last_name}`}</Badge>
              )}
            </p>
            <dl className="grid grid-cols-2 gap-3 text-sm">
              <div><dt className="text-xs text-bodytext">Family</dt><dd className="font-medium">{detail.family?.family_name || '—'}</dd></div>
              <div><dt className="text-xs text-bodytext">Purok</dt><dd className="font-medium">{detail.family?.purok || '—'}</dd></div>
              <div><dt className="text-xs text-bodytext">Calendar year</dt><dd className="font-medium">{detail.family?.calendar_year || '—'}</dd></div>
              <div><dt className="text-xs text-bodytext">Water</dt><dd className="font-medium">{detail.family?.water_sanitation || '—'}</dd></div>
              <div><dt className="text-xs text-bodytext">Barangay</dt><dd className="font-medium">{detail.family?.barangay?.name || '—'}</dd></div>
              {!detail.official && (
                <div>
                  <dt className="text-xs text-bodytext">Family head (one per family)</dt>
                  <dd>
                    {detailLoading ? <span className="text-xs text-bodytext">Loading members…</span> : (
                      <select
                        className={inputCls}
                        value={dfHead?.id || ''}
                        disabled={setFamHead.isPending}
                        onChange={(e) => e.target.value && setFamHead.mutate(+e.target.value)}
                        aria-label="Family head"
                      >
                        <option value="">Select head…</option>
                        {dfMembers.map((x) => <option key={x.id} value={x.id}>{x.first_name} {x.last_name}</option>)}
                      </select>
                    )}
                  </dd>
                </div>
              )}
            </dl>
            {(detailLoading ? [] : (detailFam?.households || detail.households || [])).map((h) => (
              <div key={h.id} className="rounded-lg border border-ld p-3">
                <p className="text-sm font-semibold">{h.household_name} <span className="font-normal text-bodytext">({h.household_no}){h.is_4ps ? ' · 4Ps' : ''}</span></p>
                <ul className="mt-1.5 space-y-1 text-sm text-slate-700">
                  {(h.members || []).map((x) => (
                    <li key={x.id}>
                      {x.first_name} {x.middle_name || ''} {x.last_name}
                      {x.is_head && <Badge tone="teal" className="ml-1.5">Head</Badge>}
                      <span className="text-bodytext"> · {formatDate(x.birth_date)} · {x.sex} · {x.relationship} · {x.civil_status}</span>
                    </li>
                  ))}
                  {(h.members || []).length === 0 && <li className="text-xs text-bodytext">No members recorded.</li>}
                </ul>
              </div>
            ))}
          </div>
        )}
      </Modal>
    </div>
  )
}
