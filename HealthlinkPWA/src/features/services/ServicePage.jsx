import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { Send, Eye } from 'lucide-react'
import api from '../../services/api'
import { PageHeader, Button, Badge, Card, Spinner, Updating } from '../../components/ui/ui'
import { DataTable } from '../../components/tables/DataTable'
import { ExportButton } from '../../components/reports/ExportButton'
import { Modal } from '../../components/modals/Modal'
import { useModal } from '../../components/modals/useModal'
import { inputCls } from '../../lib/form'
import { formatDate } from '../../lib/format'
import { pendingPayloads, allRows } from '../../services/db'
import { roundFromDate } from '../../lib/preload'
import { isNetDown } from '../../lib/net'
import { useToast } from '../../components/ui/Toaster'

const memberCell = (r) => (
  <span>{r.member ? `${r.member.first_name || ''} ${r.member.last_name || ''}` : (r.member_label || `#${r.member_id}`)} {r._queued && <Badge tone="amber" className="ml-1">Queued</Badge>}</span>
)

const CONFIG = {
  deworming: {
    // R7 end-state (designs/dv-eligibility-lists.md §10): the D/V workflow
    // starts at the eligibility list, so the note points there. The criteria
    // sentence itself stays true and is unchanged.
    title: 'Deworming', note: (<>Eligible: 1–19 years old, every 6 months. Shows PHN-received records only.{' '}<Link to="/eligibility" className="text-primary underline-offset-2 hover:underline">Who's eligible?</Link></>),
    typeLabel: 'deworming',
    columns: [
      { key: 'member', label: 'Member', render: memberCell },
{ key: 'date_given', label: 'Date given', render: (r) => formatDate(r.date_given) }, { key: 'deworming_type', label: 'Type' },
    { key: 'quantity', label: 'Qty' }, { key: 'round', label: 'Round', render: (r) => `${r.round ?? roundFromDate(r.date_given)}nd` }, { key: 'calendar_year', label: 'Year' },
    ],
  },
  vitamin_a: {
    title: 'Vitamin A', note: (<>Eligible: 6–59 months old, every 6 months. Shows PHN-received records only.{' '}<Link to="/eligibility" className="text-primary underline-offset-2 hover:underline">Who's eligible?</Link></>),
    typeLabel: 'vitamin_a',
    columns: [
      { key: 'member', label: 'Child', render: memberCell },
      { key: 'date_given', label: 'Date given', render: (r) => formatDate(r.date_given) }, { key: 'quantity', label: 'Qty' },
    { key: 'round', label: 'Round', render: (r) => `${r.round ?? roundFromDate(r.date_given)}nd` }, { key: 'calendar_year', label: 'Year' },
    ],
  },
  family_planning: {
    title: 'Family Planning', note: 'Eligible: women 15+ years old, annual record. Records are collected on the Data Collection page.',
    typeLabel: 'family_planning',
    columns: [
      { key: 'member', label: 'Member', render: memberCell },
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

// Service records browser (BHW).
// - Deworming and Vitamin A: manual dose entry is closed (R7) — the D/V
//   workflow starts at the eligibility list (/eligibility), and doses are
//   shown here only once received: one read-only list, the same for every
//   role, with no collection or submit path from this page.
// - Family planning keeps its two-tab flow: Submitted = the FP records the
//   server returns for this account (read-only; official=1 is a documented
//   no-op for FP, so rows may predate PHN receipt and carry no "Official"
//   badge); Ready to Submit = synced records whose household data is official,
//   submittable as batches. A record can only be submitted once its household
//   is officially received. Collection (with eligibility checks) lives on
//   Data Collection.
export function ServicePage({ type, icon: Icon }) {
  const cfg = CONFIG[type]
  // PHN-only types read received data and nothing else; family planning is
  // the only service still collected and submitted from this page.
  const phnReceivedOnly = type === 'deworming' || type === 'vitamin_a'
  const qc = useQueryClient()
  const toast = useToast()
  const [tab, setTab] = useState(phnReceivedOnly ? 'submitted' : 'ready')
  const [year, setYear] = useState(new Date().getFullYear())
  const [armAll, setArmAll] = useState(false)
  const detailModal = useModal()
  const [detail, setDetail] = useState(null) // service record (submitted, ready, or queued)
  const yearOptions = [new Date().getFullYear() + 1, new Date().getFullYear(), new Date().getFullYear() - 1, new Date().getFullYear() - 2]

  // Deworming and Vitamin A are semiannual, so each round is submitted as its own
// batch. Family planning is an annual record and has no round, so the filter
// only appears for the two semiannual services.
const isSemiannual = type === 'deworming' || type === 'vitamin_a'
const [round, setRound] = useState('')
// Dose-date range (date_given) for the two semiannual services. Either bound
// alone is legal; the backend treats both as inclusive.
const [dateFrom, setDateFrom] = useState('')
const [dateTo, setDateTo] = useState('')

// The dates ride in the query keys below as well as in the request: changing
// only a date must start a new fetch, not serve the previous dates' cache. An
// empty bound is omitted rather than sent as '' — the round param's pattern.
// staleTime: 0 keeps both lists fresh on every (re)entry — including the
// revert case: switching back to a previously-fetched key within the global
// staleTime (providers.jsx:7, 30s) otherwise serves that key's cached list
// with no refetch (N7). react-query's key-change fetch decision
// (queryObserver.js shouldFetchOptionally) is gated on staleness and ignores
// refetchOnMount, so the fix is a per-query staleTime; the global QueryClient
// default is untouched.
const baseParams = { type, calendar_year: year || undefined, per_page: 100, ...(round ? { round } : {}), ...(dateFrom ? { date_from: dateFrom } : {}), ...(dateTo ? { date_to: dateTo } : {}) }
const { data: submitted, isLoading: subLoading, isFetching: subFetching, error: subError, refetch: refetchSub } = useQuery({
    queryKey: ['service-official', type, year, round, dateFrom, dateTo],
    queryFn: async () => (await api.get('/deworming', { params: { ...baseParams, official: 1 } })).data.data,
    enabled: tab === 'submitted',
    staleTime: 0,
  })
  // Ready-to-submit exists only for family planning now: the ?submittable
  // request is never issued for the two PHN-only types (whose submittable set
  // is empty server-side anyway).
  const { data, isLoading, isFetching, isError, refetch } = useQuery({
    queryKey: ['service-ready', type, year, round, dateFrom, dateTo],
    queryFn: async () => (await api.get('/deworming', { params: { ...baseParams, submittable: 1 } })).data.data,
    enabled: !phnReceivedOnly && tab === 'ready',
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

  const submitMutation = useMutation({
    mutationFn: async ({ label, rows }) => {
      const first = rows[0]
      if (!first?.barangay_id && !first?.member) throw new Error('Missing barangay for submission.')
      const items = rows.map((r) => ({ record_type: type, record_id: r.id }))

      // Same lookup-before-create the Households submit uses (T4b/F1b): if
      // these records already sit in one of my returned/rejected/draft
      // submissions, resubmit THAT instead of creating a second row. A submit
      // refused by the next-desk guard leaves the just-created draft saved,
      // and a retry that creates again would mint a duplicate batch once the
      // desk is staffed — resume it instead.
      const open = (await api.get('/submissions', {
        params: { status: 'returned,rejected,draft', per_page: 200 },
      })).data.data || []
      const ids = new Set(rows.map((r) => r.id))
      const existing = open.find((s) => (s.items || []).some((i) => i.record_type === type && ids.has(i.record_id)))
      if (existing) {
        await submitTransition(existing.id, 'Updated after review.')
        return { label, count: rows.length, resubmitted: true }
      }

      const sub = (await api.post('/submissions', {
        barangay_id: first.barangay_id,
        calendar_year: +(first.calendar_year || year || new Date().getFullYear()),
        submission_type: cfg.typeLabel,
        items,
      })).data.data
      await submitTransition(sub.id)
      return { label, count: rows.length, resubmitted: false }
    },
    onSuccess: ({ label, count }) => {
      qc.invalidateQueries({ queryKey: ['service-ready'] })
      qc.invalidateQueries({ queryKey: ['submissions'] })
      qc.invalidateQueries({ queryKey: ['dashboard'] })
      setArmAll(false)
      toast.success(`${label} submitted (${count} record${count === 1 ? '' : 's'}) — sent to BHW Head.`)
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
    const rows = (readyRows || []).filter((r) => !r._queued && r.barangay_id)
    if (rows.length === 0) { toast.info('Nothing ready to submit.'); return }
    // One submission per barangay (submissions are barangay-scoped).
    const byBarangay = new Map()
    for (const r of rows) {
      if (!byBarangay.has(r.barangay_id)) byBarangay.set(r.barangay_id, [])
      byBarangay.get(r.barangay_id).push(r)
    }
    ;(async () => {
      let n = 0
      for (const hhs of byBarangay.values()) {
        try {
          await submitMutation.mutateAsync({ label: 'Bulk submission', rows: hhs })
          n++
        } catch { /* per-batch error already toasted */ }
      }
      if (n > 1) toast.success(`${n} submissions sent to BHW Head.`)
    })()
  }

  return (
    <div>
      <PageHeader
        title={cfg.title}
        subtitle={cfg.note}
        icon={Icon}
        crumbs={`Home / ${cfg.title}`}
        actions={<ExportButton report={type === 'family_planning' ? 'family_planning' : 'deworming_vitamin_a'} service={type === 'family_planning' ? undefined : type} params={{ calendar_year: year || undefined, ...(round ? { round } : {}) }} label="Export" />}
      />
      <Card><div className="flex flex-wrap items-center gap-2 text-sm">
        <select className={inputCls} style={{ maxWidth: 140 }} value={year} onChange={(e) => setYear(e.target.value)} aria-label="Calendar year">
          <option value="">All years</option>
          {yearOptions.map((y) => <option key={y} value={y}>{y}</option>)}
        </select>
        {isSemiannual && (
          <select
            className={inputCls}
            style={{ maxWidth: 160 }}
            value={round}
            onChange={(e) => setRound(e.target.value)}
            aria-label="Round"
          >
            <option value="">All rounds</option>
            <option value="1">1st Round</option>
            <option value="2">2nd Round</option>
          </select>
        )}
        {isSemiannual && (
          <>
            <label className="flex items-center gap-1.5 text-bodytext">
              <span>From</span>
              <input
                className={inputCls}
                style={{ maxWidth: 160 }}
                type="date"
                value={dateFrom}
                max={dateTo || undefined}
                onChange={(e) => setDateFrom(e.target.value)}
              />
            </label>
            <label className="flex items-center gap-1.5 text-bodytext">
              <span>To</span>
              <input
                className={inputCls}
                style={{ maxWidth: 160 }}
                type="date"
                value={dateTo}
                min={dateFrom || undefined}
                onChange={(e) => setDateTo(e.target.value)}
              />
            </label>
          </>
        )}
      </div></Card>

      {!phnReceivedOnly && (
        <div className="mt-3 flex gap-2">
          {[
            // This tab row only renders for family planning (the !phnReceivedOnly
            // guard above): official=1 is a documented no-op for FP server-side,
            // so the submitted list is not PHN-received-only — the label must
            // not claim "Official" (N9).
            { key: 'submitted', label: 'Submitted' },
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
          <span className="ml-auto"><Updating fetching={tab === 'submitted' ? (!subLoading && subFetching) : (!isLoading && isFetching)} /></span>
        </div>
      )}

      {tab === 'submitted' && (
        <div className="mt-3">
          {/* Same error-surface pattern as the ready tab below: when the query
              has settled with an error, show it instead of the table. The
              server's message (e.g. a 422 for a reversed date range) is the
              actionable part; network failures keep the offline copy. */}
          {!subLoading && subError && (
            <div className="rounded-xl border border-ld bg-white p-10 text-center">
              <p className="font-medium text-slate-800">Could not load records</p>
              <p className="mx-auto mt-1 max-w-sm text-sm text-bodytext">
                {subError?.response?.data?.message
                  || (!navigator.onLine
                    ? 'You appear to be offline. Reconnect and try again — anything you saved is queued on this device.'
                    : 'The server could not be reached. Your queued records are safe on this device.')}
              </p>
              <Button size="sm" className="mx-auto mt-4" onClick={() => refetchSub()}>Try again</Button>
            </div>
          )}
          {(subLoading || !subError) && (
            <DataTable
              loading={subLoading}
              emptyTitle={phnReceivedOnly
                ? `No PHN-received ${cfg.title.toLowerCase()} records yet. Records appear here once the PHN has received them.`
                : `No ${cfg.title.toLowerCase()} records yet. Records are collected on the Data Collection page.`}
              columns={[
                ...cfg.columns,
                // The "Official" badge is only honest for the PHN-only types:
                // their rows are server-gated PHN-received. family_planning
                // ignores official=1 server-side, so its rows may predate PHN
                // receipt and must not carry the badge (A4 F-A4-3-H1).
                ...(phnReceivedOnly ? [{ key: 'official', label: '', render: () => <Badge tone="green">Official</Badge> }] : []),
                {
                  key: 'view', label: '', render: (r) => (
                    <button
                      onClick={() => { setDetail({ ...r, official: phnReceivedOnly, _submitted: !phnReceivedOnly }); detailModal.openModal() }}
                      className="flex items-center gap-1 rounded border px-2 py-0.5 text-xs hover:border-primary hover:text-primary"
                    >
                      <Eye size={13} /> View
                    </button>
                  ),
                },
              ]}
              rows={submitted || []}
            />
          )}
        </div>
      )}

      {!phnReceivedOnly && tab === 'ready' && (
        <div className="mt-3">
          <div className="mb-3 flex items-center justify-between gap-2">
            <p className="text-sm text-bodytext">
              {(readyRows || []).length} record{(readyRows || []).length === 1 ? '' : 's'} ready — household officially received, not yet submitted
            </p>
            <Button size="sm" disabled={submitMutation.isPending || (readyRows || []).filter((r) => !r._queued && r.barangay_id).length === 0} onClick={submitAll}>
              {submitMutation.isPending ? <><Spinner className="text-white" /> Submitting…</> : armAll ? 'Tap again to confirm submit-all' : <><Send size={14} /> Submit all</>}
            </Button>
          </div>
          {isLoading && <p className="flex items-center gap-2 rounded-xl border border-ld bg-white p-10 text-sm text-bodytext"><Spinner /> Loading ready records…</p>}
          {!isLoading && isError && (readyRows || []).length === 0 && (
            <div className="rounded-xl border border-ld bg-white p-10 text-center">
              <p className="font-medium text-slate-800">Could not load ready records</p>
              <Button size="sm" className="mx-auto mt-4" onClick={() => refetch()}>Try again</Button>
            </div>
          )}
          {(!isLoading && (!isError || (readyRows || []).length > 0)) && (readyRows || []).map((r) => (
            <Card
              key={r.id || r._outboxId}
              className="mb-2 cursor-pointer transition-shadow hover:shadow-md"
              onClick={() => { setDetail({ ...r, official: false }); detailModal.openModal() }}
            >
              <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="text-sm">
                  <b>{r.member ? `${r.member.first_name || ''} ${r.member.last_name || ''}` : (r.member_label || `Member #${r.member_id}`)}</b>
                  <span className="text-bodytext"> · {cfg.typeLabel === 'family_planning' ? r.status : formatDate(r.date_given)}</span>
                  {r._queued && <Badge tone="amber" className="ml-2">Queued</Badge>}
                </div>
                {!r._queued && (
                  <span onClick={(e) => e.stopPropagation()}>
                    <Button
                      size="sm" variant="outline" disabled={submitMutation.isPending}
                      onClick={() => submitMutation.mutate({ label: cfg.title, rows: [r] })}
                    >
                      {submitMutation.isPending ? <Spinner /> : <Send size={14} />} Submit
                    </Button>
                  </span>
                )}
              </div>
            </Card>
          ))}
          {!isLoading && !isError && (readyRows || []).length === 0 && (
            <div className="rounded-xl border border-dashed border-ld bg-white p-10 text-center text-sm text-bodytext">
              Nothing ready to submit. Records appear here once their household is officially received.
            </div>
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
              <div><dt className="text-xs text-bodytext">Member</dt><dd className="font-medium">{detail.member ? `${detail.member.first_name || ''} ${detail.member.last_name || ''}` : (detail.member_label || `#${detail.member_id || '—'}`)}</dd></div>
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
