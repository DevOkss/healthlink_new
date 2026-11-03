import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { useEffect, useState } from 'react'
import { Send, Eye } from 'lucide-react'
import api from '../../services/api'
import { useAuth } from '../../services/auth'
import { roleSlug } from '../../lib/role'
import { PageHeader, Button, Badge, Card, Spinner, Updating } from '../../components/ui/ui'
import { MultiSelect } from '../../components/ui/MultiSelect'
import { DataTable } from '../../components/tables/DataTable'
import { GenerateReportButton } from '../../components/reports/GenerateReportButton'
import { Modal } from '../../components/modals/Modal'
import { useModal } from '../../components/modals/useModal'
import { inputCls } from '../../lib/form'
import { formatAge, formatDate } from '../../lib/format'
import { pendingPayloads, allRows } from '../../services/db'
import { roundFromDate } from '../../lib/preload'
import { isNetDown } from '../../lib/net'
import { useToast } from '../../components/ui/Toaster'

const memberCell = (r) => (
  <span>{r.member ? `${r.member.first_name || ''} ${r.member.last_name || ''}` : (r.member_label || `#${r.member_id}`)} {r._queued && <Badge tone="amber" className="ml-1">Queued</Badge>}</span>
)
// Round 1 is January–June, round 2 July–December.
const periodLabel = (r) => (Number(r.round ?? roundFromDate(r.date_given)) === 2 ? 'July - December' : 'January - June')

const CONFIG = {
  deworming: {
    // The page lists the PHN-received doses; eligibility is re-checked at read
    // time, so an ineligible member never appears here.
    title: 'Deworming', note: 'Eligible: 1–19 years old, every 6 months. Shows PHN-received records only.',
    typeLabel: 'deworming',
    columns: [
      { key: 'member', label: 'Family Member', render: memberCell },
{ key: 'date_given', label: 'Date given', render: (r) => formatDate(r.date_given) }, { key: 'deworming_type', label: 'Type' },
    { key: 'quantity', label: 'Qty' }, { key: 'round', label: 'Period', render: (r) => periodLabel(r) }, { key: 'calendar_year', label: 'Year' },
    ],
  },
  vitamin_a: {
    title: 'Vitamin A', note: 'Eligible: 6–59 months old, every 6 months. Shows PHN-received records only.',
    typeLabel: 'vitamin_a',
    columns: [
      { key: 'member', label: 'Family Member', render: memberCell },
      { key: 'date_given', label: 'Date given', render: (r) => formatDate(r.date_given) }, { key: 'quantity', label: 'Qty' },
    { key: 'round', label: 'Period', render: (r) => periodLabel(r) }, { key: 'calendar_year', label: 'Year' },
    ],
  },
  family_planning: {
    title: 'Family Planning', note: 'Eligible: women 10–49 years old, annual record. Received by PHN lists locked surveys; collect or correct surveys on the Data Collection page.',
    typeLabel: 'family_planning',
    columns: [
      { key: 'member', label: 'Family Member', render: memberCell },
      { key: 'status', label: 'Status', render: (r) => <Badge tone={r.status === 'User' ? 'green' : 'slate'}>{r.status}</Badge> },
      { key: 'is_pregnant', label: 'Pregnant', render: (r) => (r.is_pregnant ? 'Yes' : 'No') },
      { key: 'method_used', label: 'Method' }, { key: 'calendar_year', label: 'Year' },
    ],
  },
}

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

// Service records browser.
// - Deworming and Vitamin A: PHN-supplied and read-only. The list is the
//   PHN-received doses for eligible members, with calendar-year, half-year and
//   name filters; every role sees the same list.
// - Family planning keeps its two-tab flow for the BHW: Received by PHN = the
//   surveys the PHN has received (read-only and locked); Ready to Submit =
//   synced records whose household data is official, submittable as batches.
//   Reviewing roles only get the received list. Collection and corrections
//   (with eligibility checks) live on Data Collection.
export function ServicePage({ type, icon: Icon }) {
  const cfg = CONFIG[type]
  // PHN-only types read received data and nothing else. Family planning keeps
  // its Ready-to-submit tab, but its received list is gated the same way.
  const phnReceivedOnly = type === 'deworming' || type === 'vitamin_a'
  const qc = useQueryClient()
  const toast = useToast()
  const { user } = useAuth()
  // Only the BHW originates submissions; every other role reads these pages.
  const canSubmit = roleSlug(user) === 'bhw'
  // RHM and PHN read records from several barangays at once.
  const canFilterBarangays = ['rhm', 'rhm-head', 'phn'].includes(roleSlug(user))
  // Reviewers triage family planning by barangay; the BHW only ever sees their own.
  const showsBarangay = canFilterBarangays
  const [tab, setTab] = useState(canSubmit && !phnReceivedOnly ? 'ready' : 'received')
  const [year, setYear] = useState(new Date().getFullYear())
  const [barangayIds, setBarangayIds] = useState([])
  const [fpStatus, setFpStatus] = useState('')
  const [search, setSearch] = useState('')
  const detailModal = useModal()
  const [detail, setDetail] = useState(null) // service record (received, ready, or queued)
  // Ready-to-submit selection: each selected FP record becomes its own
  // submission, so the BHW Head queue lists them individually.
  const [selected, setSelected] = useState(() => new Set())
  const yearOptions = [new Date().getFullYear() + 1, new Date().getFullYear(), new Date().getFullYear() - 1, new Date().getFullYear() - 2]

  // Deworming and Vitamin A are semiannual, so each half-year is its own
  // period. Family planning is an annual record and has no round.
const isSemiannual = type === 'deworming' || type === 'vitamin_a'
const [round, setRound] = useState('')

// The search rides in the query keys below as well as in the request: changing
// only a term must start a new fetch. An empty term is omitted rather than
// sent as ''. staleTime: 0 keeps both lists fresh on every (re)entry.
const { data: barangays } = useQuery({ queryKey: ['barangays'], queryFn: async () => (await api.get('/barangays')).data.data })
const baseParams = { type, calendar_year: year || undefined, per_page: 100, ...(round ? { round } : {}), ...(search ? { search } : {}), ...(barangayIds.length ? { barangay_ids: barangayIds } : {}), ...(type === 'family_planning' && fpStatus ? { status: fpStatus } : {}) }
// official=1 is the PHN-received gate. For family planning the backend also
// applies it to the BHW, so the Received by PHN tab lists locked surveys only.
const { data: received, isLoading: recLoading, isFetching: recFetching, error: recError, refetch: refetchReceived } = useQuery({
    queryKey: ['service-official', type, year, round, search, barangayIds.join(','), fpStatus],
    queryFn: async () => (await api.get('/deworming', { params: { ...baseParams, official: 1 } })).data.data,
    enabled: tab === 'received',
    staleTime: 0,
  })
  // Ready-to-submit exists only for family planning and only for the BHW.
  const { data, isLoading, isFetching, isError, refetch } = useQuery({
    queryKey: ['service-ready', type, year, round, search, barangayIds.join(','), fpStatus],
    queryFn: async () => (await api.get('/deworming', { params: { ...baseParams, submittable: 1 } })).data.data,
    enabled: canSubmit && !phnReceivedOnly && tab === 'ready',
    staleTime: 0,
  })
  // On-device queued rows stay visible on the Ready tab.
  const { data: localRows } = useQuery({ queryKey: ['local-service', type], queryFn: () => pendingPayloads(type === 'vitamin_a' ? 'vitaminA' : type === 'family_planning' ? 'familyPlanning' : 'deworming') })
  const { data: cachedSvc } = useQuery({
    queryKey: ['cache-service', type],
    queryFn: () => allRows(type === 'vitamin_a' ? 'vitaminA' : type === 'family_planning' ? 'familyPlanning' : 'deworming'),
  })
  const { data: cachedMembers } = useQuery({ queryKey: ['cache-members'], queryFn: () => allRows('members') })
  useEffect(() => {
    const onSynced = () => {
      qc.invalidateQueries({ queryKey: ['local-service'] })
      qc.invalidateQueries({ queryKey: ['service-ready'] })
      qc.invalidateQueries({ queryKey: ['service-official'] })
    }
    window.addEventListener('healthlink:sync-done', onSynced)
    return () => window.removeEventListener('healthlink:sync-done', onSynced)
  }, [qc])

  const memberName = (memberServerId) => {
    const x = (cachedMembers || []).find((m) => m.serverId === memberServerId)
    return x ? { first_name: x.firstName, last_name: x.lastName } : null
  }
  const cachedSvcRows = (cachedSvc || []).map((d) => ({
    id: d.serverId, member_id: d.memberServerId, member: memberName(d.memberServerId),
    date_given: d.dateGiven, deworming_type: d.dewormingType, quantity: d.quantity,
    remarks: d.remarks, calendar_year: d.calendarYear, status: d.status,
    round: d.round ?? roundFromDate(d.dateGiven),
    is_pregnant: d.isPregnant, method_used: d.methodUsed, _cached: true,
  }))
  const readyRows = isNetDown(isError) ? [...(localRows || []), ...cachedSvcRows] : [...(localRows || []), ...(data || [])]
  const selectable = (r) => !r._queued && r.barangay_id != null && r.id != null
  const selectableRows = (readyRows || []).filter(selectable)
  const selectedRows = selectableRows.filter((r) => selected.has(r.id))
  const allSelected = selectableRows.length > 0 && selectableRows.every((r) => selected.has(r.id))
  const toggleSelected = (id) => setSelected((prev) => {
    const next = new Set(prev)
    if (next.has(id)) next.delete(id)
    else next.add(id)
    return next
  })
  const toggleAll = () => setSelected(allSelected ? new Set() : new Set(selectableRows.map((r) => r.id)))

  const submitMutation = useMutation({
    // One submission per selected record: the BHW Head queue lists each FP
    // survey individually instead of collapsing a bulk pick into one batch.
    mutationFn: async (rows) => {
      // Same lookup-before-create the Households submit uses: if a record is
      // already sitting in one of my returned/rejected/draft submissions,
      // resubmit THAT instead of creating a second row.
      const open = (await api.get('/submissions', {
        params: { status: 'returned,rejected,draft', per_page: 200 },
      })).data.data || []
      let sent = 0, resubmitted = 0, failed = 0, refusedDraft = false
      let firstError = ''
      for (const r of rows) {
        try {
          const existing = open.find((s) => (s.items || []).some((i) => i.record_type === type && i.record_id === r.id))
          if (existing) {
            await submitTransition(existing.id, 'Updated after review.')
            resubmitted++
            continue
          }
          const sub = (await api.post('/submissions', {
            barangay_id: r.barangay_id,
            calendar_year: +(r.calendar_year || year || new Date().getFullYear()),
            submission_type: type,
            items: [{ record_type: type, record_id: r.id }],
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
      qc.invalidateQueries({ queryKey: ['service-ready'] })
      qc.invalidateQueries({ queryKey: ['submissions'] })
      qc.invalidateQueries({ queryKey: ['dashboard'] })
      setSelected(new Set())
      const total = sent + resubmitted
      if (failed > 0) {
        toast.error(
          `${total} submitted, ${failed} failed.${firstError ? ` ${firstError}` : ''}`
            + (refusedDraft ? ' The drafts are saved — you can submit them from Submissions once the desk is staffed.' : ''),
          8000,
        )
      } else {
        toast.success(`${total} family planning submission${total === 1 ? '' : 's'} sent to BHW Head individually${resubmitted ? ` (${resubmitted} resubmitted)` : ''}.`)
      }
    },
    onError: (e) => toast.error(e.response?.data?.message || e.message || 'Submit failed.'),
  })

  return (
    <div>
      <PageHeader
        title={cfg.title}
        subtitle={cfg.note}
        icon={Icon}
        crumbs={`Home / ${cfg.title}`}
        actions={<GenerateReportButton
          kind={type}
          defaultYear={year}
          defaultBarangayIds={barangayIds}
          defaultStatus={fpStatus}
          defaultPeriod={round}
        />}
      />
      <Card><div className="flex flex-wrap items-center gap-2 text-sm">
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
        {type === 'family_planning' && (
          <select
            className={inputCls}
            style={{ maxWidth: 160 }}
            value={fpStatus}
            onChange={(e) => setFpStatus(e.target.value)}
            aria-label="Family planning status"
          >
            <option value="">All statuses</option>
            <option value="User">User</option>
            <option value="Non-user">Non-user</option>
          </select>
        )}
        {isSemiannual && (
          <select
            className={inputCls}
            style={{ maxWidth: 180 }}
            value={round}
            onChange={(e) => setRound(e.target.value)}
            aria-label="Period"
          >
            <option value="">Both periods</option>
            <option value="1">January - June</option>
            <option value="2">July - December</option>
          </select>
        )}
        {isSemiannual && (
          <input
            className={inputCls}
            style={{ maxWidth: 240 }}
            placeholder="Search family member…"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            aria-label="Search family member"
          />
        )}
        <span className="ml-auto"><Updating fetching={tab === 'received' ? (!recLoading && recFetching) : (!isLoading && isFetching)} /></span>
      </div></Card>

      {!phnReceivedOnly && canSubmit && (
        <div className="mt-3 flex gap-2">
          {[
            // This tab row only renders for the BHW's family-planning flow;
            // reviewers see the read-only received list below.
            { key: 'received', label: 'Received by PHN' },
            { key: 'ready', label: 'Ready to Submit' },
          ].map((t) => (
            <button
              key={t.key}
              onClick={() => setTab(t.key)}
              className={`rounded-lg px-4 py-2 text-sm font-medium ${tab === t.key ? 'bg-primary text-white' : 'border border-ld bg-white text-bodytext hover:text-primary'}`}
            >
              {t.label}
            </button>
          ))}
        </div>
      )}

      {tab === 'received' && (
        <div className="mt-3">
          {/* Same error-surface pattern as the ready tab below: when the query
              has settled with an error, show it instead of the table. The
              server's message (e.g. a 422 for a reversed date range) is the
              actionable part; network failures keep the offline copy. */}
          {!recLoading && recError && (
            <div className="rounded-xl border border-ld bg-white p-10 text-center">
              <p className="font-medium text-slate-800">Could not load records</p>
              <p className="mx-auto mt-1 max-w-sm text-sm text-bodytext">
                {recError?.response?.data?.message
                  || (!navigator.onLine
                    ? 'You appear to be offline. Reconnect and try again — anything you saved is queued on this device.'
                    : 'The server could not be reached. Your queued records are safe on this device.')}
              </p>
              <Button size="sm" className="mx-auto mt-4" onClick={() => refetchReceived()}>Try again</Button>
            </div>
          )}
          {(recLoading || !recError) && (
            <DataTable
              loading={recLoading}
              emptyTitle={`No ${cfg.title.toLowerCase()} records received by the PHN yet.${type === 'family_planning' ? ' Collect surveys on the Data Collection page.' : ''}`}
              columns={[
                // Family planning shows the woman's age right beside her name;
                // the received list is the one place reviewers triage surveys.
                ...(type === 'family_planning'
                  ? [
                    cfg.columns[0],
                    { key: 'age', label: 'Age', render: (r) => formatAge(r.member?.birth_date) },
                    ...(showsBarangay
                      ? [{ key: 'barangay', label: 'Barangay', render: (r) => r.barangay || r.member?.family?.household?.barangay?.name || '—' }]
                      : []),
                    ...cfg.columns.slice(1),
                  ]
                  : cfg.columns),
                // This tab only ever lists PHN-received rows, so every row is
                // official and locked.
                { key: 'official', label: '', render: () => <Badge tone="green">Official</Badge> },
                {
                  key: 'view', label: '', render: (r) => (
                    <button
                      onClick={() => { setDetail({ ...r, official: true, _submitted: true }); detailModal.openModal() }}
                      className="flex items-center gap-1 rounded border px-2 py-0.5 text-xs hover:border-primary hover:text-primary"
                    >
                      <Eye size={13} /> View
                    </button>
                  ),
                },
              ]}
              rows={received || []}
            />
          )}
        </div>
      )}

      {canSubmit && !phnReceivedOnly && tab === 'ready' && (
        <div className="mt-3">
          <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
            <p className="text-sm text-bodytext">
              {(readyRows || []).length} record{(readyRows || []).length === 1 ? '' : 's'} ready — family officially received, not yet submitted
            </p>
            <Button
              size="sm"
              disabled={submitMutation.isPending || selectedRows.length === 0}
              onClick={() => submitMutation.mutate(selectedRows)}
            >
              {submitMutation.isPending
                ? <><Spinner className="text-white" /> Submitting…</>
                : <><Send size={14} /> Submit selected{selectedRows.length ? ` (${selectedRows.length})` : ''}</>}
            </Button>
          </div>
          {isLoading && <p className="flex items-center gap-2 rounded-xl border border-ld bg-white p-10 text-sm text-bodytext"><Spinner /> Loading ready records…</p>}
          {!isLoading && isError && (readyRows || []).length === 0 && (
            <div className="rounded-xl border border-ld bg-white p-10 text-center">
              <p className="font-medium text-slate-800">Could not load ready records</p>
              <Button size="sm" className="mx-auto mt-4" onClick={() => refetch()}>Try again</Button>
            </div>
          )}
          {!isLoading && (!isError || (readyRows || []).length > 0) && (
            <DataTable
              emptyTitle="Nothing ready to submit. Records appear here once their family is officially received."
              columns={[
                {
                  key: 'select',
                  label: (
                    <input
                      type="checkbox" checked={allSelected} onChange={toggleAll}
                      aria-label="Select all ready records"
                      className="h-4 w-4 accent-teal-700"
                    />
                  ),
                  render: (r) => (
                    <input
                      type="checkbox" checked={selected.has(r.id)} disabled={!selectable(r)}
                      onChange={() => toggleSelected(r.id)}
                      aria-label={`Select ${r.member ? `${r.member.first_name || ''} ${r.member.last_name || ''}`.trim() : `record ${r.id}`}`}
                      className="h-4 w-4 accent-teal-700 disabled:opacity-30"
                    />
                  ),
                },
                ...cfg.columns,
                {
                  key: 'queued', label: '',
                  render: (r) => (r._queued ? <Badge tone="amber">Queued — sync first</Badge> : null),
                },
                {
                  key: 'view', label: '',
                  render: (r) => (
                    <button
                      onClick={() => { setDetail({ ...r, official: false }); detailModal.openModal() }}
                      className="flex items-center gap-1 rounded border px-2 py-0.5 text-xs hover:border-primary hover:text-primary"
                    >
                      <Eye size={13} /> View
                    </button>
                  ),
                },
              ]}
              rows={readyRows || []}
            />
          )}
        </div>
      )}

      {/* Record details — submitted or not */}
      <Modal open={detailModal.open} onClose={() => { detailModal.close(); setDetail(null) }} title={`${cfg.title} record`}>
        {!detail ? <p className="text-sm text-bodytext">Loading…</p> : (
          <div className="space-y-4">
            <p>
              {detail.official
                ? <Badge tone="green">Official · PHN-received</Badge>
                : detail._queued
                  ? <Badge tone="amber">Queued on this device</Badge>
                  : detail._submitted
                    ? <Badge tone="green">Submitted</Badge>
                    : <Badge tone="amber">Ready to submit</Badge>}
            </p>
            <dl className="grid grid-cols-2 gap-3 text-sm">
              <div><dt className="text-xs text-bodytext">Family Member</dt><dd className="font-medium">{detail.member ? `${detail.member.first_name || ''} ${detail.member.last_name || ''}` : (detail.member_label || `#${detail.member_id || '—'}`)}</dd></div>
              <div><dt className="text-xs text-bodytext">Calendar year</dt><dd className="font-medium">{detail.calendar_year || '—'}</dd></div>
              {(type === 'deworming' || type === 'vitamin_a') && (
                <>
                  <div><dt className="text-xs text-bodytext">Date given</dt><dd className="font-medium">{formatDate(detail.date_given)}</dd></div>
                  <div><dt className="text-xs text-bodytext">Quantity</dt><dd className="font-medium">{detail.quantity || '—'}</dd></div>
                </>
              )}
              {type === 'deworming' && (
                <div><dt className="text-xs text-bodytext">Deworming type</dt><dd className="font-medium">{detail.deworming_type || '—'}</dd></div>
              )}
              {type === 'family_planning' && (
                <>
                  <div><dt className="text-xs text-bodytext">Status</dt><dd className="font-medium">{detail.status || '—'}</dd></div>
                  <div><dt className="text-xs text-bodytext">Pregnant</dt><dd className="font-medium">{detail.is_pregnant ? 'Yes' : 'No'}</dd></div>
                  <div><dt className="text-xs text-bodytext">Method</dt><dd className="font-medium">{detail.method_used || '—'}</dd></div>
                  <div><dt className="text-xs text-bodytext">Occupation</dt><dd className="font-medium">{detail.occupation || '—'}</dd></div>
                  <div><dt className="text-xs text-bodytext">Education</dt><dd className="font-medium">{detail.education || '—'}</dd></div>
                  <div><dt className="text-xs text-bodytext">Children</dt><dd className="font-medium">{detail.number_of_children ?? detail.children ?? '—'}</dd></div>
                </>
              )}
              {(type === 'deworming' || type === 'vitamin_a') && detail.remarks !== undefined && (
                <div className="col-span-2"><dt className="text-xs text-bodytext">Remarks</dt><dd className="font-medium">{detail.remarks || '—'}</dd></div>
              )}
            </dl>
          </div>
        )}
      </Modal>
    </div>
  )
}
