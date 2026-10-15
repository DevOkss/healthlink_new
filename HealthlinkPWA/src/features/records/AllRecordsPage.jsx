import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { ChevronDown, ChevronRight, Database, SlidersHorizontal, X } from 'lucide-react'
import api from '../../services/api'
import { inputCls } from '../../lib/form'
import { formatDate } from '../../lib/format'
import { roleSlug } from '../../lib/role'
import { useAuth } from '../../services/auth'
import { PageHeader, StatCard, Badge, Button, Spinner, Updating } from '../../components/ui/ui'
import { DataTable } from '../../components/tables/DataTable'
import { MultiSelect } from '../../components/ui/MultiSelect'
import { FilterDrawer, FilterField } from '../../components/ui/FilterDrawer'
import { Modal, Field } from '../../components/modals/Modal'
import { useModal } from '../../components/modals/useModal'

// Every household and health-service record a BHW submitted and the PHN
// received (§11). One table across all four record types, so a supervisor can
// see what was officially captured without switching pages per service.
// Scoping is enforced server-side: barangay (+purok) for BHW, cluster for RHM.
const TYPES = [
  { value: '', label: 'All record types' },
  { value: 'household', label: 'Household' },
  { value: 'deworming', label: 'Deworming' },
  { value: 'vitamin_a', label: 'Vitamin A' },
  { value: 'family_planning', label: 'Family Planning' },
  { value: 'wra', label: 'WRA (women 15–49)' },
]
const typeBadge = (t) => ({ household: 'teal', wra: 'amber', deworming: 'blue', vitamin_a: 'violet', family_planning: 'green' }[t] || 'slate')
const typeLabel = (t) => TYPES.find((x) => x.value === t)?.label || t

// Presets for the date-duration filter. "All time" clears both bounds.
const DURATIONS = [
  { value: '', label: 'All time' },
  { value: '7', label: 'Last 7 days' },
  { value: '30', label: 'Last 30 days' },
  { value: '90', label: 'Last 3 months' },
  { value: '365', label: 'Last 12 months' },
]
const shiftDays = (n) => {
  const d = new Date()
  d.setDate(d.getDate() - Number(n))
  return d.toISOString().slice(0, 10)
}

// Each renderer gets the whole row: the WRA branch carries age_years at the
// row level while the stored record types carry theirs inside detail.
const DETAIL_COLS = {
  household: (d) => `${d.household_no || '—'} · ${d.member_count ?? '—'} member${d.member_count === 1 ? '' : 's'}${d.is_4ps ? ' · 4Ps' : ''}`,
  wra: (d, r) => `Age ${r.age_years ?? '—'} · ${d.civil_status || '—'}`,
  deworming: (d) => `${d.deworming_type || '—'} · qty ${d.quantity ?? '—'}`,
  vitamin_a: (d) => `qty ${d.quantity ?? '—'}`,
  family_planning: (d) => `${d.status || '—'}${d.is_pregnant ? ' · pregnant' : ''}${d.method_used ? ` · ${d.method_used}` : ''}`,
}

const SERVICE_META = {
  deworming: { label: 'Deworming', field: 'deworming' },
  vitamin_a: { label: 'Vitamin A', field: 'vitamin_a' },
  family_planning: { label: 'Family Planning', field: 'family_planning' },
}
// Field labels for the detail modal, per record type.
const FIELDS = {
  household: [['household_no', 'Household No.'], ['household_name', 'Household'], ['is_4ps', '4Ps'], ['member_count', 'Members']],
  wra: [['birth_date', 'Birth'], ['sex', 'Sex'], ['relationship', 'Relationship'], ['civil_status', 'Civil Status'], ['philhealth_id', 'PhilHealth']],
  member: [['birth_date', 'Birth'], ['sex', 'Sex'], ['relationship', 'Relationship'], ['civil_status', 'Civil Status'], ['philhealth_id', 'PhilHealth']],
  deworming: [['date_given', 'Date Given'], ['deworming_type', 'Type'], ['quantity', 'Quantity'], ['remarks', 'Remarks']],
  vitamin_a: [['date_given', 'Date Given'], ['quantity', 'Quantity'], ['remarks', 'Remarks']],
  family_planning: [['status', 'Status'], ['is_pregnant', 'Pregnant'], ['method_used', 'Method'], ['education', 'Education'], ['occupation', 'Occupation'], ['number_of_children', 'Children'], ['monthly_income', 'Monthly Income']],
}

// One member, expandable. Collapsed shows who they are; expanded shows every
// field plus the services recorded against them.
function MemberRow({ m, open, onToggle }) {
  const d = m.detail || {}
  const nSvc = Object.values(m.services || {}).reduce((n, a) => n + a.length, 0)
  return (
    <div className="overflow-hidden rounded-lg border border-ld">
      <button
        type="button"
        onClick={onToggle}
        aria-expanded={open}
        className="flex w-full items-center justify-between gap-2 bg-slate-50 px-3 py-2 text-left hover:bg-lightprimary"
      >
        <span className="min-w-0">
          <span className="block truncate text-sm font-medium text-slate-800">
            {m.name}
            {m.is_head && <span className="ml-1.5 text-xs font-normal text-primary">Head</span>}
          </span>
          <span className="block truncate text-xs text-bodytext">
            {d.relationship || '—'} · {m.age_years != null ? `${m.age_years} yrs` : 'age unknown'} · {d.sex || '—'}
            {nSvc > 0 && ` · ${nSvc} service record${nSvc === 1 ? '' : 's'}`}
          </span>
        </span>
        <span className="flex shrink-0 items-center gap-1.5">
          {open ? <ChevronDown size={16} /> : <ChevronRight size={16} />}
        </span>
      </button>

      {open && (
        <div className="space-y-3 px-3 py-2">
          <dl className="grid gap-x-6 gap-y-1.5 sm:grid-cols-3">
            {(FIELDS.member || []).map(([k, label]) => (
              <div key={k}>
                <dt className="text-[11px] uppercase tracking-wide text-bodytext">{label}</dt>
                <dd className="text-sm text-slate-700">{k === 'birth_date' && d[k] ? formatDate(d[k]) : cellText(d, k)}</dd>
              </div>
            ))}
            <div>
              <dt className="text-[11px] uppercase tracking-wide text-bodytext">Age</dt>
              <dd className="text-sm text-slate-700">{m.age_years != null ? `${m.age_years} years` : '—'}</dd>
            </div>
          </dl>

          {Object.values(SERVICE_META).map((s) => {
            const rows = m.services?.[s.field] || []
            return (
              <div key={s.field}>
                <p className="mb-1 text-xs font-semibold text-slate-700">
                  {s.label} <span className="font-normal text-bodytext">({rows.length})</span>
                </p>
                {rows.length === 0 ? (
                  <p className="text-xs text-bodytext">None recorded.</p>
                ) : (
                  <ul className="space-y-1">
                    {rows.map((r, i) => (
                      <li key={i} className="flex flex-wrap items-center gap-x-3 gap-y-0.5 border-t border-dashed border-ld pt-1 text-xs text-slate-600">
                        <span className="text-bodytext">Date:</span> {formatDate(r.date)}
                        {Object.keys(r).filter((k) => k !== 'date' && k !== 'date_given').map((k) => (
                          <span key={k}><span className="text-bodytext">{k.replace(/_/g, ' ')}:</span> {cellText(r, k)}</span>
                        ))}
                      </li>
                    ))}
                  </ul>
                )}
              </div>
            )
          })}
        </div>
      )}
    </div>
  )
}

// One official record in full, plus the same household in earlier years.
// Official records are locked once the PHN receives them, so the history is
// the household's per-year copies rather than a change log.
function RecordDetail({ type, id, open, onClose }) {
  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['record', type, id],
    queryFn: async () => (await api.get(`/records/${type}/${id}`)).data,
    enabled: open && !!id,
  })
  const row = data?.data
  const hh = data?.household
  const members = hh?.members || []
  const [openMember, setOpenMember] = useState(null)
  const fields = FIELDS[row?.record_type] || []
  const years = data?.history?.years || []
  const prev = years.filter((y) => !y.current)

  return (
    <Modal size="xl" open={open} onClose={onClose} title={row ? `${typeLabel(row.record_type)} record` : 'Record'}>
      {isLoading && <p className="flex items-center gap-2 text-sm text-bodytext"><Spinner /> Loading…</p>}
      {isError && (
        <div className="rounded-lg border border-ld p-4 text-center text-sm">
          <p className="font-medium text-slate-800">Could not load this record</p>
          <p className="mt-1 text-bodytext">It may be outside your scope, or already removed.</p>
          <Button size="sm" className="mx-auto mt-3" onClick={() => refetch()}>Try again</Button>
        </div>
      )}
      {row && (
        <div className="space-y-5">
          <div className="flex flex-wrap items-center gap-2">
            <Badge tone="green">Official — PHN received</Badge>
            <Badge tone={typeBadge(row.record_type)}>{typeLabel(row.record_type)}</Badge>
            {row.calendar_year && <span className="text-xs text-bodytext">Calendar year {row.calendar_year}</span>}
          </div>

          <dl className="grid gap-x-6 gap-y-2 sm:grid-cols-2">
            {row.member && <Field label="Member"><span className="text-sm text-slate-700">{row.member}</span></Field>}
            {row.household && <Field label="Household"><span className="text-sm text-slate-700">{row.household}</span></Field>}
            {row.family && <Field label="Family"><span className="text-sm text-slate-700">{row.family}</span></Field>}
            {row.barangay && <Field label="Barangay"><span className="text-sm text-slate-700">{row.barangay}</span></Field>}
            {row.purok && <Field label="Purok"><span className="text-sm text-slate-700">{row.purok}</span></Field>}
            {row.date && <Field label="Date"><span className="text-sm text-slate-700">{formatDate(row.date)}</span></Field>}
            {fields.map(([k, label]) => (
              <Field key={k} label={label}><span className="text-sm text-slate-700">{cellText(row.detail, k)}</span></Field>
            ))}
          </dl>

          <div>
            <p className="mb-1.5 text-sm font-semibold">
              Members of this household <span className="font-normal text-bodytext">({members.length})</span>
            </p>
            {members.length === 0 ? (
              <p className="text-xs text-bodytext">No members on this record.</p>
            ) : (
              <div className="space-y-1.5">
                {members.map((m) => (
                  <MemberRow
                    key={m.id}
                    m={m}
                    open={openMember === m.id}
                    onToggle={() => setOpenMember((cur) => (cur === m.id ? null : m.id))}
                  />
                ))}
              </div>
            )}
          </div>

          <div>
            <p className="mb-1.5 text-sm font-semibold">Previous years</p>
            {prev.length === 0 ? (
              <p className="text-xs text-bodytext">
                No earlier year on record for this household{data?.history?.matched_by ? ` (matched by ${data.history.matched_by})` : ''}.
              </p>
            ) : (
              <>
                <p className="mb-2 text-xs text-bodytext">
                  Matched by {data.history.matched_by}. Official records are locked once received, so each year keeps its own copy.
                </p>
                <div className="overflow-x-auto rounded-lg border border-ld">
                  <table className="min-w-full text-xs">
                    <thead>
                      <tr className="border-b border-ld text-left text-bodytext">
                        <th className="px-3 py-2 font-medium">Year</th>
                        <th className="px-3 py-2 font-medium">Household</th>
                        <th className="px-3 py-2 font-medium">Members</th>
                        {Object.values(SERVICE_META).map((s) => <th key={s.field} className="px-3 py-2 font-medium">{s.label}</th>)}
                      </tr>
                    </thead>
                    <tbody>
                      {years.map((y) => (
                        <tr key={y.household_id} className={`border-b border-ld last:border-0 ${y.current ? 'bg-lightprimary/40' : ''}`}>
                          <td className="px-3 py-2 font-medium text-slate-800">
                            {y.calendar_year}
                            {y.current && <span className="ml-1 font-normal text-primary">this one</span>}
                          </td>
                          <td className="px-3 py-2 text-slate-700">
                            {y.household_name}{y.is_4ps ? ' · 4Ps' : ''}
                            <span className="block text-bodytext">
                              {y.members.length ? y.members.map((m) => `${m.name} (${m.age_years ?? '?'})`).join(', ') : 'No members'}
                            </span>
                          </td>
                          <td className="px-3 py-2 tabular-nums text-slate-700">{y.members.length}</td>
                          {Object.values(SERVICE_META).map((s) => (
                            <td key={s.field} className="px-3 py-2 tabular-nums text-slate-700">{y.services?.[s.field] ?? 0}</td>
                          ))}
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </>
            )}
          </div>
        </div>
      )}
    </Modal>
  )
}
const cellText = (d, key) => {
  const v = d?.[key]
  if (v === true) return 'Yes'
  if (v === false) return 'No'
  if (v === null || v === undefined || v === '') return '—'
  return String(v)
}

export function AllRecordsPage() {
  const { user } = useAuth()
  const [type, setType] = useState('')
  const [duration, setDuration] = useState('')
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const [barangayIds, setBarangayIds] = useState([])
  const [purok, setPurok] = useState('')
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const detail = useModal()
  const [detailRef, setDetailRef] = useState(null)
  const openDetail = (r) => { setDetailRef({ type: r.record_type, id: r.record_id }); detail.openModal() }
  const [drawer, setDrawer] = useState(false)

  // Removable summary of what is applied, so the state stays visible with the
  // drawer closed.
  const chips = [
    search && { key: 'search', label: `“${search}”`, clear: () => { setSearch(''); setPage(1) } },
    type && { key: 'type', label: typeLabel(type), clear: () => { setType(''); setPage(1) } },
    duration && { key: 'duration', label: DURATIONS.find((d) => d.value === duration)?.label, clear: () => applyDuration('') },
    (from || to) && { key: 'dates', label: `${from || '…'} → ${to || '…'}`, clear: () => { setFrom(''); setTo(''); setDuration(''); setPage(1) } },
    barangayIds.length > 0 && {
      key: 'barangays',
      label: barangayIds.length === 1
        ? (barangays || []).find((b) => String(b.id) === String(barangayIds[0]))?.name || '1 barangay'
        : `${barangayIds.length} barangays`,
      clear: () => { setBarangayIds([]); setPage(1) },
    },
    purok && { key: 'purok', label: `Purok ${purok}`, clear: () => { setPurok(''); setPage(1) } },
  ].filter(Boolean)
  const activeCount = chips.length
  const clearAll = () => {
    setSearch(''); setType(''); setDuration(''); setFrom(''); setTo('')
    setBarangayIds([]); setPurok(''); setPage(1)
  }

  // Applying a preset moves the cursor and writes explicit bounds; the bounds
  // stay editable afterwards so a supervisor can narrow to an exact window.
  const applyDuration = (v) => {
    setDuration(v)
    if (!v) { setFrom(''); setTo(''); }
    else { setFrom(shiftDays(v)); setTo(new Date().toISOString().slice(0, 10)) }
    setPage(1)
  }

  const { data: barangays } = useQuery({ queryKey: ['barangays'], queryFn: async () => (await api.get('/barangays')).data.data })
  const { data, isLoading, isFetching, isError, refetch } = useQuery({
    queryKey: ['records', type, from, to, barangayIds, purok, search, page],
    queryFn: async () => (await api.get('/records', {
      params: {
        type: type || undefined,
        date_from: from || undefined,
        date_to: to || undefined,
        barangay_ids: barangayIds.length ? barangayIds.join(',') : undefined,
        purok: purok || undefined,
        search: search || undefined,
        per_page: 25,
        page,
      },
    })).data,
  })

  const rows = data?.data || []
  const meta = data?.meta || {}
  const counts = meta.counts || {}
  const lastPage = meta.last_page || 1
  const slug = roleSlug(user)
  const unit = slug === 'bhw' || slug === 'bhw-head' ? 'your barangay' : (slug === 'rhm' || slug === 'rhm-head' ? 'your cluster' : 'all Tangub City')

  return (
    <div>
      <PageHeader
        title="All Records"
        subtitle={`Official records received by the PHN — scoped to ${unit}.`}
        icon={Database}
        crumbs="Home / All Records"
        actions={
          <span className="flex items-center gap-2">
            {!isLoading && <Updating fetching={isFetching} />}
            <Button size="sm" variant="outline" onClick={() => setDrawer(true)}>
              <SlidersHorizontal size={15} /> Filters
              {activeCount > 0 && (
                <span className="ml-1 rounded-full bg-primary px-1.5 py-0.5 text-[10px] font-medium text-white">{activeCount}</span>
              )}
            </Button>
          </span>
        }
      />

      <div className="mb-6 grid gap-6 sm:grid-cols-2 lg:grid-cols-5">
        <StatCard label="Households" value={counts.household ?? '—'} tint="bg-lightprimary text-primary" />
        <StatCard label="Deworming" value={counts.deworming ?? '—'} tint="bg-sky-50 text-sky-700" />
        <StatCard label="Vitamin A" value={counts.vitamin_a ?? '—'} tint="bg-violet-50 text-violet-700" />
        <StatCard label="Family Planning" value={counts.family_planning ?? '—'} tint="bg-green-50 text-green-700" />
        <StatCard label="WRA (15–49)" value={counts.wra ?? '—'} tint="bg-amber-50 text-amber-700" />
      </div>

      {chips.length > 0 && (
        <div className="mb-6 flex flex-wrap items-center gap-1.5">
          <span className="text-xs text-bodytext">Filtered by</span>
          {chips.map((c) => (
            <button
              key={c.key}
              onClick={c.clear}
              title={`Remove ${c.label}`}
              className="inline-flex items-center gap-1 rounded-full bg-lightprimary px-2.5 py-1 text-xs text-primary hover:bg-primary hover:text-white"
            >
              {c.label} <X size={11} />
            </button>
          ))}
        </div>
      )}

      <FilterDrawer
        open={drawer}
        onClose={() => setDrawer(false)}
        activeCount={activeCount}
        onClear={clearAll}
      >
        <FilterField label="Search name">
          <input className={inputCls} placeholder="Search household or member…" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1) }} />
        </FilterField>
        <FilterField label="Record type">
          <select className={inputCls} value={type} onChange={(e) => { setType(e.target.value); setPage(1) }}>
            {TYPES.map((t) => <option key={t.value} value={t.value}>{t.label}</option>)}
          </select>
        </FilterField>
        <FilterField label="Date duration">
          <select className={inputCls} value={duration} onChange={(e) => applyDuration(e.target.value)}>
            {DURATIONS.map((d) => <option key={d.value} value={d.value}>{d.label}</option>)}
          </select>
        </FilterField>
        <div className="grid grid-cols-2 gap-3">
          <FilterField label="From">
            <input className={inputCls} type="date" value={from} onChange={(e) => { setFrom(e.target.value); setDuration(''); setPage(1) }} />
          </FilterField>
          <FilterField label="To">
            <input className={inputCls} type="date" value={to} onChange={(e) => { setTo(e.target.value); setDuration(''); setPage(1) }} />
          </FilterField>
        </div>
        <FilterField label={`Barangay${barangayIds.length ? ` (${barangayIds.length} selected)` : ''}`}>
          <MultiSelect
            options={(barangays || []).map((b) => ({ id: b.id, label: b.name }))}
            value={barangayIds}
            onChange={(v) => { setBarangayIds(v); setPage(1) }}
            allLabel="All barangays"
            ariaLabel="Filter by barangay"
            searchable
          />
        </FilterField>
        <FilterField label="Purok">
          <input className={inputCls} placeholder="Any purok" value={purok} onChange={(e) => { setPurok(e.target.value); setPage(1) }} />
        </FilterField>
      </FilterDrawer>

      <DataTable
        loading={isLoading} error={isError} onRetry={() => refetch()}
        emptyTitle="No official records match these filters — only PHN-received submissions appear here."
        onRowClick={openDetail}
        columns={[
          { key: 'record_type', label: 'Type', render: (r) => <Badge tone={typeBadge(r.record_type)}>{typeLabel(r.record_type)}</Badge> },
          { key: 'date', label: 'Date', render: (r) => formatDate(r.date) },
          {
            key: 'member_count', label: 'Members', align: 'right',
            render: (r) => <span className="tabular-nums">{r.member_count ?? 0}</span>,
          },
          { key: 'household', label: 'Household', render: (r) => r.household || '—' },
          { key: 'family', label: 'Family', render: (r) => r.family || '—' },
          { key: 'barangay', label: 'Barangay', render: (r) => r.barangay || '—' },
          { key: 'purok', label: 'Purok', render: (r) => r.purok || '—' },
          { key: 'detail', label: 'Details', render: (r) => (DETAIL_COLS[r.record_type] ? DETAIL_COLS[r.record_type](r.detail || {}, r) : '—') },
          { key: 'calendar_year', label: 'Year' },
        ]}
        rows={rows}
      />

      {meta.total > 0 && lastPage > 1 && (
        <div className="mt-3 flex items-center justify-between text-xs text-bodytext">
          <span>Page {meta.page} of {lastPage} · {meta.total} record{meta.total === 1 ? '' : 's'}</span>
          <span className="flex gap-1.5">
            <button disabled={page <= 1} onClick={() => setPage((p) => Math.max(1, p - 1))} className="rounded-md border border-ld px-2.5 py-1 disabled:opacity-40">Previous</button>
            <button disabled={page >= lastPage} onClick={() => setPage((p) => p + 1)} className="rounded-md border border-ld px-2.5 py-1 disabled:opacity-40">Next</button>
          </span>
        </div>
      )}

      <RecordDetail
        type={detailRef?.type}
        id={detailRef?.id}
        open={detail.open}
        onClose={() => { detail.close(); setDetailRef(null) }}
      />
    </div>
  )
}
