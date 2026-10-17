import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { Venus } from 'lucide-react'
import api from '../../services/api'
import { PageHeader, StatCard, Badge, Updating } from '../../components/ui/ui'
import { DataTable } from '../../components/tables/DataTable'
import { ExportButton } from '../../components/reports/ExportButton'
import { inputCls } from '../../lib/form'

// Women of Reproductive Age (10–49). Family planning keeps its 15+ gate,
// so the 10–14 band is WRA but not FP-eligible.
// Official PHN-received records by default, working list via toggle.
export function WraPage() {
  const [barangayId, setBarangayId] = useState('')
  const [purok, setPurok] = useState('')
  const [search, setSearch] = useState('')
  const [officialOnly, setOfficialOnly] = useState(true)
  const { data: barangays } = useQuery({ queryKey: ['barangays'], queryFn: async () => (await api.get('/barangays')).data.data })
  const { data, isLoading, isFetching, isError, refetch } = useQuery({
    queryKey: ['wra', barangayId, purok, search, officialOnly],
    queryFn: async () => (await api.get('/wra', {
      params: {
        barangay_id: barangayId || undefined,
        purok: purok || undefined,
        search: search || undefined,
        official: officialOnly ? 1 : 0,
      },
    })).data,
  })
  const rows = data?.data || []
  const summary = data?.summary || {}
  return (
    <div>
      <PageHeader
        title="WRA — Women of Reproductive Age"
        subtitle="Women aged 10–49. Family planning is for ages 15 and up."
        icon={Venus}
        crumbs="Home / WRA"
        actions={<ExportButton report="wra" params={{ calendar_year: new Date().getFullYear() }} label="Export" />}
      />
      <div className="grid gap-6 sm:grid-cols-2 lg:grid-cols-4">
        <StatCard label="Total WRA (10–49)" value={summary.total ?? '—'} tint="bg-lightprimary text-primary" />
        <StatCard label="Ages 10–14" value={summary.age_10_14 ?? '—'} tint="bg-amber-50 text-amber-700" />
        <StatCard label="Ages 15–19" value={summary.age_15_19 ?? '—'} tint="bg-lightsecondary text-sky-700" />
        <StatCard label="Ages 20–49" value={summary.age_20_49 ?? '—'} tint="bg-violet-50 text-violet-700" />
      </div>
      <div className="mb-3 mt-4 flex flex-wrap gap-2">
        <select className={inputCls} style={{ maxWidth: 260 }} value={barangayId} onChange={(e) => setBarangayId(e.target.value)} aria-label="Barangay">
          <option value="">All barangays</option>
          {(barangays || []).map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
        </select>
        <input className={inputCls} style={{ maxWidth: 160 }} placeholder="Purok…" value={purok} onChange={(e) => setPurok(e.target.value)} aria-label="Purok" />
        <input className={inputCls} style={{ maxWidth: 260 }} placeholder="Search name…" value={search} onChange={(e) => setSearch(e.target.value)} aria-label="Search" />
        <label className="flex items-center gap-2 rounded-lg border border-ld px-3 text-sm text-slate-700">
          <input type="checkbox" checked={officialOnly} onChange={(e) => setOfficialOnly(e.target.checked)} className="accent-teal-700" />
          Official only <span className="text-xs text-bodytext">(PHN-received)</span>
        </label>
        {!isLoading && <Updating fetching={isFetching} />}
      </div>
      <DataTable
        loading={isLoading} error={isError} onRetry={() => refetch()}
        emptyTitle="No women of reproductive age on record yet"
        columns={[
          { key: 'first_name', label: 'First' }, { key: 'last_name', label: 'Last' },
          { key: 'age_years', label: 'Age' },
          { key: 'birth_date', label: 'Birth', render: (r) => String(r.birth_date || '').slice(0, 10) },
          { key: 'barangay', label: 'Barangay', render: (r) => r.household?.family?.barangay?.name || '—' },
          { key: 'purok', label: 'Purok', render: (r) => r.household?.family?.purok || '—' },
          { key: 'household', label: 'Household', render: (r) => r.household?.household_name || '—' },
          { key: 'official', label: '', render: () => (officialOnly ? <Badge tone="green">Official</Badge> : null) },
        ]}
        rows={rows}
      />
    </div>
  )
}
