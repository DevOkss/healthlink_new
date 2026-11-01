import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { useMemo, useState } from 'react'
import { Home, Send, BadgeCheck, Eye } from 'lucide-react'
import api from '../../services/api'
import { PageHeader, Button, Card, Badge, Spinner, Updating } from '../../components/ui/ui'
import { MultiSelect } from '../../components/ui/MultiSelect'
import { DataTable } from '../../components/tables/DataTable'
import { Modal } from '../../components/modals/Modal'
import { useModal } from '../../components/modals/useModal'
import { inputCls } from '../../lib/form'
import { formatDate } from '../../lib/format'
import { SANITATION_FIELDS, sanitationSlugSet } from '../../lib/sanitation'
import { SyncBadge } from '../../components/status/SyncBadge'
import { GenerateReportButton } from '../../components/reports/GenerateReportButton'
import { useToast } from '../../components/ui/Toaster'
import { useAuth } from '../../services/auth'
import { roleSlug } from '../../lib/role'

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

// Households browse + submit staging.
// - Tab 1 "Official": households in PHN-received submissions (read-only).
// - Tab 2 "Ready to submit": synced working households, submittable as a
//   whole or per household. Field collection lives on Data Collection.
// Only the BHW can submit, so reviewers see just the official tab.
export function HouseholdsPage() {
  const qc = useQueryClient()
  const toast = useToast()
  const { user } = useAuth()
  const canSubmit = roleSlug(user) === 'bhw'
  // RHM and PHN cover several barangays, so they can narrow the official list.
  const canFilterBarangays = ['rhm', 'rhm-head', 'phn'].includes(roleSlug(user))
  const [tab, setTab] = useState(canSubmit ? 'ready' : 'official')
  const [year, setYear] = useState(new Date().getFullYear())
  const [barangayIds, setBarangayIds] = useState([])
  const [hhSearch, setHhSearch] = useState('')
  const [armAll, setArmAll] = useState(false)
  const detailModal = useModal()
  const [detail, setDetail] = useState(null) // { household, official }
  // Full household (families + members) for the detail modal.
  const { data: detailFam, isLoading: detailLoading } = useQuery({
    queryKey: ['household', detail?.household?.id],
    queryFn: async () => (await api.get(`/households/${detail.household.id}`)).data.data,
    enabled: detailModal.open && !!detail?.household?.id,
  })
  const setFamHead = useMutation({
    mutationFn: async ({ familyId, head_member_id }) => (await api.put(`/families/${familyId}`, { head_member_id })).data,
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['household', detail?.household?.id] })
      toast.success('Household head set.')
    },
    onError: (e) => toast.error(e.response?.data?.message || 'Failed to set head.'),
  })
  const dfFamilies = detailFam?.families || detail?.household?.families || []
  const dfMembers = dfFamilies.flatMap((f) => f.members || [])
  // Headship is the member's is_head flag (one per family); relationship is free text.
  const dfHead = dfMembers.find((x) => x.is_head)
  const setHead = (memberId) => {
    const family = dfFamilies.find((f) => (f.members || []).some((m) => m.id === memberId))
    if (family) setFamHead.mutate({ familyId: family.id, head_member_id: memberId })
  }
  const detailSanitation = sanitationSlugSet(detailFam?.sanitation_types || detail?.household?.sanitation_types)
  const yearOptions = [new Date().getFullYear() + 1, new Date().getFullYear(), new Date().getFullYear() - 1, new Date().getFullYear() - 2]

  const baseParams = {
    calendar_year: year || undefined,
    search: hhSearch || undefined,
    barangay_ids: barangayIds.length ? barangayIds : undefined,
    per_page: 500,
  }
  const { data: barangays } = useQuery({ queryKey: ['barangays'], queryFn: async () => (await api.get('/barangays')).data.data })
  const { data: official, isLoading: offLoading, isFetching: offFetching, isError: offError, refetch: refetchOff } = useQuery({
    queryKey: ['households-official', year, hhSearch, barangayIds.join(',')],
    queryFn: async () => (await api.get('/households', { params: { ...baseParams, official: 1 } })).data.data,
    enabled: tab === 'official',
  })
  const { data: ready, isLoading: readyLoading, isFetching: readyFetching, isError: readyError, refetch: refetchReady } = useQuery({
    queryKey: ['households-ready', year, hhSearch, barangayIds.join(',')],
    queryFn: async () => (await api.get('/households', { params: { ...baseParams, submittable: 1 } })).data.data,
    enabled: canSubmit && tab === 'ready',
  })

  // The server now returns top-level households, each with its families.
  const readyByHousehold = useMemo(() => (ready || []).map((h) => ({ household: h, families: h.families || [] })), [ready])

  const itemsFor = (households) => {
    const items = []
    for (const h of households) {
      items.push({ record_type: 'household', record_id: h.id })
      for (const f of (h.families || [])) {
        for (const x of (f.members || [])) items.push({ record_type: 'member', record_id: x.id })
      }
    }
    return items
  }

  const submitMutation = useMutation({
    // One submission per household. The review queue lists submissions, so a
    // batch carrying several households collapses into one grouped row;
    // "Submit all" still sends everything, but each household keeps its own
    // batch and appears individually at the BHW Head's desk.
    mutationFn: async ({ households: hhs }) => {
      // If a record is already sitting in one of my returned/rejected/draft
      // submissions, resubmit THAT instead of creating a second row. The
      // corrections were applied to the same records in place, so the existing
      // submission_items already point at the updated data.
      const open = (await api.get('/submissions', {
        params: { status: 'returned,rejected,draft', per_page: 200 },
      })).data.data || []
      let sent = 0, resubmitted = 0, failed = 0, refusedDraft = false
      let firstError = ''
      for (const h of hhs) {
        const barangay = h.barangay_id
        if (!barangay) { failed++; continue }
        try {
          const items = itemsFor([h])
          const existing = open.find((s) => (s.items || []).some((i) => i.record_type === 'household' && i.record_id === h.id))
          if (existing) {
            await submitTransition(existing.id, 'Updated after review.')
            resubmitted++
            continue
          }
          const hasMembers = items.some((i) => i.record_type === 'member')
          const sub = (await api.post('/submissions', {
            barangay_id: barangay, calendar_year: +year || new Date().getFullYear(),
            submission_type: hasMembers ? 'mixed' : 'household', items,
          })).data.data
          await submitTransition(sub.id)
          sent++
        } catch (e) {
          failed++
          if (e.transitionRefused) refusedDraft = true
          if (!firstError) firstError = e.response?.data?.message || e.message || ''
        }
      }
      return { sent, resubmitted, failed, refusedDraft, firstError }
    },
    onSuccess: ({ sent, resubmitted, failed, refusedDraft, firstError }) => {
      qc.invalidateQueries({ queryKey: ['households-ready'] })
      qc.invalidateQueries({ queryKey: ['submissions'] })
      qc.invalidateQueries({ queryKey: ['dashboard'] })
      setArmAll(false)
      const total = sent + resubmitted
      if (failed > 0) {
        toast.error(
          `${total} household${total === 1 ? '' : 's'} submitted, ${failed} failed.${firstError ? ` ${firstError}` : ''}`
            + (refusedDraft ? ' The drafts are saved — you can submit them from Submissions once the account exists.' : ''),
          8000,
        )
      } else {
        toast.success(`${total} household${total === 1 ? '' : 's'} submitted to BHW Head${resubmitted ? ` (${resubmitted} resubmitted)` : ''}.`)
      }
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
    const rows = (ready || []).filter((h) => h.barangay_id)
    if (rows.length === 0) { toast.info('Nothing ready to submit.'); return }
    submitMutation.mutate({ households: rows })
  }

  return (
    <div>
      <PageHeader
        title="Households"
        subtitle="Official PHN-received records, and working records ready to submit."
        icon={Home}
        crumbs="Home / Households"
        actions={<span className="flex flex-wrap items-center gap-2">
          <SyncBadge />
          <GenerateReportButton kind="household" defaultYear={year} defaultBarangayIds={barangayIds} />
        </span>}
      />
      <Card><div className="flex flex-wrap gap-2 text-sm">
        <select className={inputCls} style={{ maxWidth: 140 }} value={year} onChange={(e) => setYear(e.target.value)} aria-label="Calendar year">
          <option value="">All years</option>
          {yearOptions.map((y) => <option key={y} value={y}>{y}</option>)}
        </select>
        {canFilterBarangays && (
          <MultiSelect
            options={(barangays || []).map((b) => ({ id: b.id, label: b.name }))}
            value={barangayIds}
            onChange={setBarangayIds}
            allLabel="All barangays"
            ariaLabel="Filter by barangay"
            maxWidth={220}
            searchable
          />
        )}
        <input className={inputCls} style={{ maxWidth: 260 }} placeholder="Search household no. or family name…" value={hhSearch} onChange={(e) => setHhSearch(e.target.value)} aria-label="Search household or family" />
      </div></Card>

      <div className="mt-3 flex gap-2">
        {[
          { key: 'official', label: 'Official (PHN-received)' },
          ...(canSubmit ? [{ key: 'ready', label: 'Ready to submit' }] : []),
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
              { key: 'household_no', label: 'Household No.', render: (r) => r.household_no || '—' }, { key: 'household_name', label: 'Household' },
              { key: 'family', label: 'Families', render: (r) => (r.families || []).map((f) => f.family_name).join(', ') || '—' },
              { key: 'barangay', label: 'Barangay', render: (r) => r.barangay?.name || '—' },
              { key: 'members', label: 'Family Members', render: (r) => (r.families || []).reduce((n, f) => n + (f.members?.length || 0), 0) },
              { key: 'official', label: '', render: () => <Badge tone="green"><BadgeCheck size={12} /> Official</Badge> },
              {
                key: 'view', label: '', render: (r) => (
                  <button
                    onClick={() => { setDetail({ household: r, official: true }); detailModal.openModal() }}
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

      {canSubmit && tab === 'ready' && (
        <div className="mt-3">
          <div className="mb-3 flex items-center justify-between gap-2">
            <p className="text-sm text-bodytext">{readyByHousehold.length} household{readyByHousehold.length === 1 ? '' : 's'} with records ready to submit</p>
            <Button size="sm" disabled={submitMutation.isPending || readyByHousehold.length === 0} onClick={submitAll}>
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
          {!readyLoading && !readyError && readyByHousehold.length === 0 && (
            <div className="rounded-xl border border-dashed border-ld bg-white p-10 text-center text-sm text-bodytext">
              Nothing ready to submit. Collect records on the Data Collection page — they appear here once synced.
            </div>
          )}
          {readyByHousehold.map((g) => (
            <Card
              key={g.household.id}
              className="mb-3 cursor-pointer transition-shadow hover:shadow-md"
              onClick={() => { setDetail({ household: g.household, official: false }); detailModal.openModal() }}
            >
              <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                  <h3 className="font-semibold">{g.household.household_name || 'Household'} <span className="text-xs font-normal text-bodytext">{g.household.household_no ? `· ${g.household.household_no}` : ''} · {g.household.purok}</span></h3>
                  <p className="text-xs text-bodytext">
                    {g.families.length} famil{g.families.length === 1 ? 'y' : 'ies'} · {g.families.reduce((n, f) => n + (f.members?.length || 0), 0)} family members
                  </p>
                </div>
                <span onClick={(e) => e.stopPropagation()}>
                  <Button
                    size="sm" variant="outline" disabled={submitMutation.isPending}
                    onClick={() => submitMutation.mutate({ households: [g.household] })}
                  >
                    {submitMutation.isPending ? <Spinner /> : <Send size={14} />} Submit household
                  </Button>
                </span>
              </div>
              <ul className="mt-2 divide-y divide-slate-100 text-sm">
                {g.families.map((f) => (
                  <li key={f.id} className="py-1.5 text-slate-700">
                    <b>{f.family_name}</b>
                    <span className="text-bodytext"> · {(f.members || []).map((x) => `${x.first_name} ${x.last_name}`).join(', ') || 'no family members'}{f.is_4ps ? ' · 4Ps' : ''}</span>
                  </li>
                ))}
              </ul>
            </Card>
          ))}
        </div>
      )}

      {/* Record details — submitted or not */}
      <Modal open={detailModal.open} onClose={() => { detailModal.close(); setDetail(null) }} title={detail?.household?.household_name || 'Record details'}>
        {!detail ? <p className="text-sm text-bodytext">Loading…</p> : (
          <div className="space-y-4">
            <p className="flex flex-wrap items-center gap-2">
              {detail.official
                ? <Badge tone="green"><BadgeCheck size={12} /> Official · PHN-received</Badge>
                : <Badge tone="amber">Ready to submit</Badge>}
              {dfHead && (
                <Badge tone="teal">Household head: {`${dfHead.first_name} ${dfHead.last_name}`}</Badge>
              )}
            </p>
            <dl className="grid grid-cols-2 gap-3 text-sm">
              <div><dt className="text-xs text-bodytext">Household</dt><dd className="font-medium">{detail.household?.household_name || '—'}</dd></div>
              <div><dt className="text-xs text-bodytext">Household No.</dt><dd className="font-medium">{detail.household?.household_no || '—'}</dd></div>
              <div><dt className="text-xs text-bodytext">Purok</dt><dd className="font-medium">{detail.household?.purok || '—'}</dd></div>
              <div><dt className="text-xs text-bodytext">Calendar year</dt><dd className="font-medium">{detail.household?.calendar_year || '—'}</dd></div>
              <div><dt className="text-xs text-bodytext">Water</dt><dd className="font-medium">{detail.household?.water_sanitation || '—'}</dd></div>
              <div><dt className="text-xs text-bodytext">Barangay</dt><dd className="font-medium">{detail.household?.barangay?.name || '—'}</dd></div>
              {!detail.official && canSubmit && (
                <div>
                  <dt className="text-xs text-bodytext">Household head (one per family)</dt>
                  <dd>
                    {detailLoading ? <span className="text-xs text-bodytext">Loading family members…</span> : (
                      <select
                        className={inputCls}
                        value={dfHead?.id || ''}
                        disabled={setFamHead.isPending}
                        onChange={(e) => e.target.value && setHead(+e.target.value)}
                        aria-label="Household head"
                      >
                        <option value="">Select household head…</option>
                        {dfMembers.map((x) => <option key={x.id} value={x.id}>{x.first_name} {x.last_name}</option>)}
                      </select>
                    )}
                  </dd>
                </div>
              )}
            </dl>
            <div>
              <p className="mb-1.5 text-sm font-semibold">Environmental sanitation</p>
              {detailLoading ? (
                <p className="text-xs text-bodytext">Loading sanitation…</p>
              ) : (
                <div className="grid gap-1.5 sm:grid-cols-2">
                  {SANITATION_FIELDS.map(({ slug, label }) => {
                    const withIt = detailSanitation.has(slug)
                    return (
                      <div key={slug} className={`flex items-center justify-between gap-2 rounded-lg border px-3 py-1.5 text-sm ${withIt ? 'border-primary bg-lightprimary text-primary' : 'border-ld text-bodytext'}`}>
                        <span>{label}</span>
                        <span className="text-xs font-medium">{withIt ? 'With' : 'Without'}</span>
                      </div>
                    )
                  })}
                </div>
              )}
            </div>
            {(detailLoading ? [] : dfFamilies).map((f) => (
              <div key={f.id} className="rounded-lg border border-ld p-3">
                <p className="text-sm font-semibold">Family: {f.family_name} <span className="font-normal text-bodytext">{f.is_4ps ? ' · 4Ps' : ''}</span></p>
                <p className="mt-1.5 text-xs font-medium text-bodytext">Family members</p>
                <ul className="mt-1 space-y-1 text-sm text-slate-700">
                  {(f.members || []).map((x) => (
                    <li key={x.id}>
                      {x.first_name} {x.middle_name || ''} {x.last_name}
                      {x.is_head && <Badge tone="teal" className="ml-1.5">Household Head</Badge>}
                      <span className="text-bodytext"> · {formatDate(x.birth_date)} · {x.sex} · {x.relationship} · {x.civil_status}</span>
                    </li>
                  ))}
                  {(f.members || []).length === 0 && <li className="text-xs text-bodytext">No family members recorded.</li>}
                </ul>
              </div>
            ))}
          </div>
        )}
      </Modal>
    </div>
  )
}
