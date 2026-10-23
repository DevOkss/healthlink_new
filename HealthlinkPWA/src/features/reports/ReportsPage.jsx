import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { FileText, Download, FileSpreadsheet } from 'lucide-react'
import api from '../../services/api'
import { useAuth } from '../../services/auth'
import { PageHeader, Button, Badge, Spinner, Updating, StatCard } from '../../components/ui/ui'
import { DataTable } from '../../components/tables/DataTable'
import { downloadReport } from '../../lib/downloadReport'
import { useToast } from '../../components/ui/Toaster'
import { MultiSelect } from '../../components/ui/MultiSelect'
import { FilterDrawer, FilterField } from '../../components/ui/FilterDrawer'
import { inputCls } from '../../lib/form'
import { roleSlug } from '../../lib/role'

// Survey reports (§17). Every one is built from officially received records
// and clipped server-side to the caller's scope, so the filters here only ever
// narrow what they were already allowed to see.
const BLANK = {
  report: 'household', calendar_year: new Date().getFullYear(),
  barangay_ids: [], purok: '', bhw_user_id: '', search: '',
}

// Which filters each report actually uses, so the drawer doesn't offer fields
// that the chosen report ignores.
const FILTERS_FOR = {
  household: ['calendar_year', 'barangay_ids', 'purok'],
  family_planning: ['calendar_year', 'purok', 'bhw_user_id'],
  wra: ['calendar_year', 'barangay_ids', 'purok', 'search'],
  masterlist: ['calendar_year', 'barangay_ids', 'purok', 'bhw_user_id'],
  deworming_vitamin_a: ['calendar_year', 'barangay_ids', 'purok', 'bhw_user_id'],
}
const DESC = {
  household: 'Per household head, with member totals and each sanitation feature marked with or without.',
  family_planning: 'One row per woman on the family-planning programme, with her husband’s details.',
  wra: 'Women aged 10–49, with family-planning status and pregnancy.',
  masterlist: 'Every officially recorded household member, with PhilHealth, status and 4Ps.',
  deworming_vitamin_a: 'Deworming and Vitamin A services given, by member.',
}
const yearOptions = [1, 0, -1, -2].map((n) => new Date().getFullYear() + n)

export function ReportsPage() {
  const toast = useToast()
  const { user } = useAuth()
  const [f, setF] = useState(BLANK)
  const [drawer, setDrawer] = useState(false)
  const set = (patch) => setF((v) => ({ ...v, ...patch }))

  const { data: catalogue } = useQuery({
    queryKey: ['report-catalogue'],
    queryFn: async () => (await api.get('/reports/surveys')).data.data,
  })
  const { data: barangays } = useQuery({ queryKey: ['barangays'], queryFn: async () => (await api.get('/barangays')).data.data })
  // Only the head roles may ask for the BHW filter list: GET /users is
  // role-gated server-side (bhw-head/rhm-head/admin), so a rhm/phn page load
  // would otherwise draw a guaranteed 403 pair (N8). Their reports keep the
  // built-in "All BHWs" option. Admin never reaches this page (no nav link),
  // so it is not in the allow list.
  const { data: bhws } = useQuery({
    queryKey: ['users-bhw'],
    queryFn: async () => (await api.get('/users', { params: { role: 'bhw', per_page: 200 } })).data.data,
    enabled: ['bhw-head', 'rhm-head'].includes(roleSlug(user)),
  })

  const active = FILTERS_FOR[f.report] || []
  const params = {
    calendar_year: f.calendar_year,
    barangay_ids: f.barangay_ids.length ? f.barangay_ids.join(',') : undefined,
    purok: f.purok || undefined,
    bhw_user_id: f.bhw_user_id || undefined,
    search: f.search || undefined,
    limit: 100,
  }
  const { data, isLoading, isFetching, isError, refetch } = useQuery({
    queryKey: ['report-preview', f.report, params],
    queryFn: async () => (await api.get(`/reports/surveys/${f.report}`, { params })).data,
    enabled: !!f.report,
  })

  const columns = data?.columns || []
  const rows = data?.data || []
  const meta = data?.meta || {}
  const label = (catalogue || []).find((c) => c.key === f.report)?.label || 'Report'

  const chips = [
    { k: 'year', t: `${f.calendar_year}` },
    f.barangay_ids.length && { k: 'barangays', t: `${f.barangay_ids.length} barangay(s)` },
    f.purok && { k: 'purok', t: `Purok ${f.purok}` },
    f.bhw_user_id && { k: 'bhw', t: (bhws || []).find((b) => String(b.id) === String(f.bhw_user_id))?.name || 'BHW' },
    f.search && { k: 'search', t: `“${f.search}”` },
  ].filter(Boolean)

  // Exports go through the authenticated axios instance. A plain window.open
  // carries no bearer token, so Sanctum would bounce it to a login route this
  // API-only app does not define.
  const [dlBusy, setDlBusy] = useState(null)
  const dl = async (format) => {
    setDlBusy(format)
    try {
      const name = await downloadReport(f.report, format, params)
      toast.success(`Downloaded ${name}`)
    } catch (e) {
      const body = e.response?.data
      const msg = (body && typeof body === 'object' && (body.message || body.error)) || e.response?.statusText || e.message
      toast.error(msg || 'Export failed.')
    } finally {
      setDlBusy(null)
    }
  }

  return (
    <div>
      <PageHeader
        title="Reports"
        subtitle="Official records received by the PHN, exported per calendar year."
        icon={FileText}
        crumbs="Home / Reports"
        actions={
          <span className="flex items-center gap-2">
            {!isLoading && <Updating fetching={isFetching} />}
            <Button size="sm" variant="outline" onClick={() => setDrawer(true)}>Filters</Button>
            <Button size="sm" variant="outline" onClick={() => dl('excel')} disabled={isLoading || !!dlBusy}>
              <FileSpreadsheet size={15} /> {dlBusy === 'excel' ? 'Preparing…' : 'Excel'}
            </Button>
            <Button size="sm" onClick={() => dl('pdf')} disabled={isLoading || !!dlBusy}>
              <Download size={15} /> {dlBusy === 'pdf' ? 'Preparing…' : 'PDF'}
            </Button>
          </span>
        }
      />

      {/* Report picker */}
      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        {(catalogue || []).map((c) => (
          <button
            key={c.key}
            onClick={() => set({ report: c.key })}
            className={`rounded-xl border p-4 text-left transition ${f.report === c.key
              ? 'border-primary bg-lightprimary'
              : 'border-ld bg-white hover:border-primary'}`}
          >
            <p className="font-semibold text-slate-800">{c.label}</p>
            <p className="mt-0.5 text-xs text-bodytext">{DESC[c.key]}</p>
          </button>
        ))}
        {!catalogue && <p className="flex items-center gap-2 text-sm text-bodytext"><Spinner /> Loading reports…</p>}
      </div>

      <div className="mb-4 mt-5 grid gap-4 sm:grid-cols-4">
        <StatCard label="Records" value={meta.total ?? '—'} tint="bg-lightprimary text-primary" />
        <StatCard label="Calendar Year" value={meta.calendar_year ?? '—'} tint="bg-slate-100 text-slate-700" />
        <StatCard label="Barangay" value={meta.barangay ?? '—'} tint="bg-sky-50 text-sky-700" />
        <StatCard label="Purok" value={meta.purok ?? '—'} tint="bg-violet-50 text-violet-700" />
      </div>

      <div className="mb-3 flex flex-wrap items-center gap-2">
        <h2 className="text-sm font-semibold">{label}</h2>
        <Badge tone="green">Official only</Badge>
        {meta.shown != null && meta.total > meta.shown && (
          <span className="text-xs text-bodytext">showing first {meta.shown} of {meta.total}</span>
        )}
        {chips.map((c) => (
          <span key={c.k} className="rounded-full bg-slate-100 px-2.5 py-1 text-xs text-slate-600">{c.t}</span>
        ))}
      </div>

      <DataTable
        loading={isLoading}
        error={isError}
        onRetry={() => refetch()}
        emptyTitle={`No official ${label.toLowerCase()} records for these filters`}
        columns={columns.map((c) => ({
          key: c[0], label: c[1],
          render: (r) => (r[c[0]] === null || r[c[0]] === undefined || r[c[0]] === '' ? '—' : String(r[c[0]])),
        }))}
        rows={rows}
      />

      <FilterDrawer open={drawer} onClose={() => setDrawer(false)} activeCount={chips.length} onClear={() => setF(BLANK)}>
        <FilterField label="Calendar year">
          <select className={inputCls} value={f.calendar_year} onChange={(e) => set({ calendar_year: +e.target.value })}>
            {yearOptions.map((y) => <option key={y} value={y}>{y}</option>)}
          </select>
        </FilterField>
        {active.includes('barangay_ids') && (
          <FilterField label={`Barangay${f.barangay_ids.length ? ` (${f.barangay_ids.length} selected)` : ''}`}>
            <MultiSelect
              options={(barangays || []).map((b) => ({ id: b.id, label: b.name }))}
              value={f.barangay_ids}
              onChange={(v) => set({ barangay_ids: v })}
              allLabel="All barangays"
              ariaLabel="Filter by barangay"
              searchable
            />
          </FilterField>
        )}
        {active.includes('purok') && (
          <FilterField label="Purok">
            <input className={inputCls} placeholder="Any purok" value={f.purok} onChange={(e) => set({ purok: e.target.value })} />
          </FilterField>
        )}
        {active.includes('bhw_user_id') && (
          <FilterField label="Name of BHW">
            <select className={inputCls} value={f.bhw_user_id} onChange={(e) => set({ bhw_user_id: e.target.value })}>
              <option value="">All BHWs</option>
              {(bhws || []).map((u) => <option key={u.id} value={u.id}>{u.name} ({u.username})</option>)}
            </select>
          </FilterField>
        )}
        {active.includes('search') && (
          <FilterField label="Search name">
            <input className={inputCls} placeholder="Name…" value={f.search} onChange={(e) => set({ search: e.target.value })} />
          </FilterField>
        )}
      </FilterDrawer>
    </div>
  )
}