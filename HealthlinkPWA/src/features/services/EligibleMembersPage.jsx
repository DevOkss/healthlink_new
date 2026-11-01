import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { Syringe, Pill } from 'lucide-react'
import api from '../../services/api'
import { PageHeader, Badge, Card, Updating } from '../../components/ui/ui'
import { DataTable } from '../../components/tables/DataTable'
import { GenerateReportButton } from '../../components/reports/GenerateReportButton'
import { inputCls } from '../../lib/form'
import { formatDate } from '../../lib/format'

const CONFIG = {
  deworming: {
    title: 'Deworming',
    note: 'Eligible at the selected period: 1–19 years old. Generated from PHN-received households — no submission needed.',
    icon: Syringe,
    ageKey: 'age_years',
    ageLabel: 'Age (years)',
  },
  vitamin_a: {
    title: 'Vitamin A',
    note: 'Eligible at the selected period: 6–59 months old. Generated from PHN-received households — no submission needed.',
    icon: Pill,
    ageKey: 'age_months',
    ageLabel: 'Age (months)',
  },
}

// Read-only D/V roster: the eligible members of PHN-received households. It is
// generated from the household survey once the PHN receives it; there is no
// dose list and no submission path for these services.
export function EligibleMembersPage({ type }) {
  const cfg = CONFIG[type]
  const [year, setYear] = useState(new Date().getFullYear())
  const [period, setPeriod] = useState('')
  const [search, setSearch] = useState('')
  const yearOptions = [new Date().getFullYear() + 1, new Date().getFullYear(), new Date().getFullYear() - 1, new Date().getFullYear() - 2]
  const { data, isLoading, isFetching, isError, refetch } = useQuery({
    queryKey: ['eligible-members', type, year, period, search],
    queryFn: async () => (await api.get('/eligible-members', {
      params: {
        type,
        calendar_year: year || undefined,
        period: period || undefined,
        search: search || undefined,
        per_page: 200,
      },
    })).data,
  })
  const rows = data?.data || []
  const total = data?.summary?.total ?? rows.length

  return (
    <div>
      <PageHeader
        title={cfg.title}
        subtitle={cfg.note}
        icon={cfg.icon}
        crumbs={`Home / ${cfg.title}`}
        actions={<GenerateReportButton kind={type} defaultYear={year} defaultPeriod={period} />}
      />
      <Card><div className="flex flex-wrap items-center gap-2 text-sm">
        <select className={inputCls} style={{ maxWidth: 140 }} value={year} onChange={(e) => setYear(e.target.value)} aria-label="Calendar year">
          <option value="">All years</option>
          {yearOptions.map((y) => <option key={y} value={y}>{y}</option>)}
        </select>
        <select className={inputCls} style={{ maxWidth: 190 }} value={period} onChange={(e) => setPeriod(e.target.value)} aria-label="Period">
          <option value="">All periods</option>
          <option value="1">January to June</option>
          <option value="2">July to December</option>
        </select>
        <input
          className={inputCls}
          style={{ maxWidth: 260 }}
          placeholder="Search name…"
          value={search}
          onChange={(e) => setSearch(e.target.value)}
          aria-label="Search family member"
        />
        <span className="ml-auto flex items-center gap-2 text-bodytext">{total} eligible <Updating fetching={isFetching} /></span>
      </div></Card>
      <div className="mt-3">
        <DataTable
          loading={isLoading} error={isError} onRetry={() => refetch()}
          emptyTitle="No eligible members yet. They appear automatically once the PHN receives their household."
          columns={[
            { key: 'last_name', label: 'Last' },
            { key: 'first_name', label: 'First' },
            { key: cfg.ageKey, label: cfg.ageLabel, render: (r) => r[cfg.ageKey] ?? '—' },
            { key: 'sex', label: 'Sex' },
            { key: 'birth_date', label: 'Birth date', render: (r) => formatDate(r.birth_date) },
            { key: 'barangay', label: 'Barangay', render: (r) => r.family?.household?.barangay?.name || '—' },
            { key: 'purok', label: 'Purok', render: (r) => r.family?.household?.purok || '—' },
            { key: 'household', label: 'Household', render: (r) => r.family?.household?.household_name || '—' },
            { key: 'family', label: 'Family', render: (r) => r.family?.family_name || '—' },
            { key: 'official', label: '', render: () => <Badge tone="green">Official</Badge> },
          ]}
          rows={rows}
        />
      </div>
    </div>
  )
}
