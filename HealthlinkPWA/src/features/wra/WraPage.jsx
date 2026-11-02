import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { Venus } from 'lucide-react'
import api from '../../services/api'
import { PageHeader, StatCard, Badge, Updating } from '../../components/ui/ui'
import { MultiSelect } from '../../components/ui/MultiSelect'
import { DataTable } from '../../components/tables/DataTable'
import { GenerateReportButton } from '../../components/reports/GenerateReportButton'
import { inputCls } from '../../lib/form'

// Women of Reproductive Age (10–49), generated from PHN-received households.
// A woman appears as soon as her household is received; a Family Planning
// survey is optional and supplies the status/method details when present.
export function WraPage() {
  const [barangayIds, setBarangayIds] = useState([])
  const [fpStatus, setFpStatus] = useState('')
  const [purok, setPurok] = useState('')
  const [search, setSearch] = useState('')
  const [year, setYear] = useState(new Date().getFullYear())
  const yearOptions = [new Date().getFullYear() + 1, new Date().getFullYear(), new Date().getFullYear() - 1, new Date().getFullYear() - 2]
  const { data: barangays } = useQuery({ queryKey: ['barangays'], queryFn: async () => (await api.get('/barangays')).data.data })
  const { data, isLoading, isFetching, isError, refetch } = useQuery({
    queryKey: ['wra', barangayIds.join(','), purok, search, year, fpStatus],
    queryFn: async () => (await api.get('/wra', {
      params: {
        barangay_ids: barangayIds.length ? barangayIds : undefined,
        status: fpStatus || undefined,
        purok: purok || undefined,
        search: search || undefined,
        calendar_year: year || undefined,
        per_page: 200,
      },
    })).data,
  })
  const rows = data?.data || []
  const summary = data?.summary || {}
  return (
    <div>
      <PageHeader
        title="WRA — Women of Reproductive Age"
        subtitle="Women aged 10–49 in PHN-received households."
        icon={Venus}
        crumbs="Home / WRA"
        actions={<GenerateReportButton
          kind="wra"
          defaultYear={year}
          defaultBarangayIds={barangayIds}
          defaultStatus={fpStatus}
        />}
      />
      <div className="grid gap-6 sm:grid-cols-2 lg:grid-cols-4">
        <StatCard label="Total WRA (10–49)" value={summary.total ?? '—'} tint="bg-lightprimary text-primary" />
        <StatCard label="Ages 10–14" value={summary.age_10_14 ?? '—'} tint="bg-amber-50 text-amber-700" />
        <StatCard label="Ages 15–19" value={summary.age_15_19 ?? '—'} tint="bg-lightsecondary text-sky-700" />
        <StatCard label="Ages 20–49" value={summary.age_20_49 ?? '—'} tint="bg-violet-50 text-violet-700" />
      </div>
      <div className="mb-3 mt-4 flex flex-wrap gap-2">
        <select className={inputCls} style={{ maxWidth: 140 }} value={year} onChange={(e) => setYear(e.target.value)} aria-label="Calendar year">
          <option value="">All years</option>
          {yearOptions.map((y) => <option key={y} value={y}>{y}</option>)}
        </select>
        <MultiSelect
          options={(barangays || []).map((b) => ({ id: b.id, label: b.name }))}
          value={barangayIds}
          onChange={setBarangayIds}
          allLabel="All barangays"
          ariaLabel="Barangay"
          maxWidth={240}
          searchable
        />
        <select className={inputCls} style={{ maxWidth: 160 }} value={fpStatus} onChange={(e) => setFpStatus(e.target.value)} aria-label="Family planning status">
          <option value="">All statuses</option>
          <option value="User">User</option>
          <option value="Non-user">Non-user</option>
        </select>
        <input className={inputCls} style={{ maxWidth: 160 }} placeholder="Purok…" value={purok} onChange={(e) => setPurok(e.target.value)} aria-label="Purok" />
        <input className={inputCls} style={{ maxWidth: 260 }} placeholder="Search name…" value={search} onChange={(e) => setSearch(e.target.value)} aria-label="Search" />
        {!isLoading && <Updating fetching={isFetching} />}
      </div>
      <DataTable
        loading={isLoading} error={isError} onRetry={() => refetch()}
        emptyTitle="No women of reproductive age in PHN-received households yet"
        columns={[
          { key: 'first_name', label: 'First' }, { key: 'last_name', label: 'Last' },
          { key: 'age_years', label: 'Age' },
          { key: 'birth_date', label: 'Birth', render: (r) => String(r.birth_date || '').slice(0, 10) },
          { key: 'barangay', label: 'Barangay', render: (r) => r.barangay || '—' },
          { key: 'purok', label: 'Purok', render: (r) => r.purok || '—' },
          {
            key: 'family_planning', label: 'Family Planning',
            render: (r) => <Badge tone={r.family_planning?.status === 'User' ? 'green' : 'slate'}>{r.family_planning?.status || '—'}</Badge>,
          },
          { key: 'pregnant', label: 'Pregnant', render: (r) => (r.family_planning ? (r.family_planning.is_pregnant ? 'Yes' : 'No') : '—') },
          { key: 'method', label: 'Method', render: (r) => r.family_planning?.method_used || '—' },
          { key: 'year', label: 'Year', render: (r) => r.family_planning?.calendar_year || '—' },
          { key: 'official', label: '', render: () => <Badge tone="green">PHN-received</Badge> },
        ]}
        rows={rows}
      />
    </div>
  )
}
