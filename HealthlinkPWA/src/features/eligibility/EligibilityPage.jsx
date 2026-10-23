import { useQuery } from '@tanstack/react-query'
import { useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { UserCheck } from 'lucide-react'
import api from '../../services/api'
import { useAuth } from '../../services/auth'
import { roleSlug } from '../../lib/role'
import { PageHeader, StatCard, Button, Updating } from '../../components/ui/ui'
import { DataTable } from '../../components/tables/DataTable'
import { inputCls } from '../../lib/form'
import { ageYears, ageMonths } from '../../lib/eligibility'

// D/V eligibility lists (design of record: designs/dv-eligibility-lists.md,
// plan phase E5). One page, one cohort query per selected type. The endpoint
// is official-only by construction (contracts/eligibility.yaml): every row is
// a member of a PHN-received household, scoped server-side — the filters
// below narrow, they never widen. calendar_year is deliberately never sent:
// it narrows the received-set lookup only and is not a cohort filter (§5).
// Online-only by design (D6): a derived, age-dynamic cohort must not be
// cached — offline, DataTable's offline-aware error card is the state.

const TYPES = [
  { value: 'deworming', label: 'Deworming' },
  { value: 'vitamin_a', label: 'Vitamin A' },
]

const SUBTITLES = {
  deworming: (unit) => `Members aged 1–19 from PHN-received households — scoped to ${unit}.`,
  vitamin_a: (unit) => `Children aged 6–59 months from PHN-received households — scoped to ${unit}.`,
}

const TILE_LABELS = {
  deworming: 'Deworming-eligible (ages 1–19)',
  vitamin_a: 'Vitamin A-eligible (6–59 months)',
}

// Same scoped-unit mapping AllRecordsPage ships: bhw/bhw-head read their
// barangay, rhm/rhm-head their cluster, phn the whole city.
const unitFor = (slug) => (slug === 'bhw' || slug === 'bhw-head' ? 'your barangay' : (slug === 'rhm' || slug === 'rhm-head' ? 'your cluster' : 'all Tangub City'))

// The contract declares no age attribute on the row: derive it from
// birth_date with the shipped date-fns helpers — whole years for deworming,
// whole months for Vitamin A — so the displayed age agrees with the window
// boundaries the backend pins. tabular-nums keeps the column scannable.
const ageCell = (type) => (r) => (
  <span className="tabular-nums">
    {type === 'deworming' ? `${ageYears(r.birth_date)} yrs` : `${ageMonths(r.birth_date)} mos`}
  </span>
)

export function EligibilityPage() {
  const { user } = useAuth()
  const navigate = useNavigate()
  const [type, setType] = useState('deworming')
  const [barangayId, setBarangayId] = useState('')
  const [purok, setPurok] = useState('')
  const [purokInput, setPurokInput] = useState('')
  const [search, setSearch] = useState('')
  const [searchInput, setSearchInput] = useState('')
  const [page, setPage] = useState(1)
  const unit = unitFor(roleSlug(user))
  const isPhn = roleSlug(user) === 'phn'

  const { data: barangays } = useQuery({ queryKey: ['barangays'], queryFn: async () => (await api.get('/barangays')).data.data })

  // staleTime: 0 — a key change must refetch, never serve the previous
  // filter's cached list (the ServicePage N7 lesson).
  const { data, isLoading, isFetching, isError, refetch } = useQuery({
    queryKey: ['eligibility', type, barangayId, purok, search, page],
    queryFn: async () => (await api.get('/eligibility', {
      params: {
        type,
        barangay_id: barangayId || undefined,
        purok: purok || undefined,
        search: search || undefined,
        per_page: 25,
        page,
      },
    })).data,
    staleTime: 0,
  })

  // Search debounce (~400 ms, design §5 / NN/g): results refresh after a
  // short inactivity window; the Updating pill gives immediate feedback in
  // the meantime. Purok and the barangay select are discrete picks and apply
  // immediately on commit.
  useEffect(() => {
    if (searchInput === search) return undefined
    const t = setTimeout(() => { setSearch(searchInput); setPage(1) }, 400)
    return () => clearTimeout(t)
  }, [searchInput, search])

  // The contract's two 200 shapes branch on shape before anything reads
  // summary.total — the short form carries no summary key, so reading it
  // would throw (the contract's "most important asymmetry" warning):
  // - { data: [], meta: { message } } → the official-gate card (§8 shape 1);
  // - full paginator + summary → tile, filters, table, pagination (shape 2).
  const isGate = Boolean(data?.meta?.message)
  const summary = data?.summary
  const rows = data?.data || []
  const lastPage = data?.last_page || 1
  const total = data?.total

  const hasFilters = Boolean(barangayId || purok || search || purokInput || searchInput)
  const resetFilters = () => {
    setBarangayId(''); setPurok(''); setPurokInput(''); setSearch(''); setSearchInput(''); setPage(1)
  }
  // Purok is a discrete value: it applies on commit (blur / Enter), not per
  // keystroke (design §5).
  const commitPurok = () => {
    if (purokInput !== purok) { setPurok(purokInput); setPage(1) }
  }

  return (
    <div>
      <PageHeader
        title="Deworming & Vitamin A Eligibility"
        subtitle={SUBTITLES[type](unit)}
        icon={UserCheck}
        crumbs="Home / Eligibility"
      />

      <div className="flex flex-wrap gap-2" role="tablist" aria-label="Eligibility type">
        {TYPES.map((t) => (
          <button
            key={t.value}
            id={`eligibility-tab-${t.value}`}
            role="tab"
            aria-selected={type === t.value}
            aria-controls="eligibility-panel"
            onClick={() => { setType(t.value); setPage(1) }}
            className={`rounded-lg px-4 py-2 text-sm font-medium ${type === t.value ? 'bg-primary text-white' : 'border border-ld bg-white text-bodytext hover:text-primary'}`}
          >
            {t.label}
          </button>
        ))}
      </div>

      {isGate ? (
        // Official-gate empty (200 short form): an expected, temporary
        // emptiness — not an error, no retry, no filters to fight. The title
        // is the server's message verbatim; receipt is the PHN's act, so the
        // one resolving action is theirs alone.
        <div id="eligibility-panel" role="tabpanel" aria-labelledby={`eligibility-tab-${type}`} className="mt-4">
          <div className="rounded-xl border border-ld bg-white p-10 text-center">
            <h2 className="text-base font-medium text-slate-800">{data.meta.message}</h2>
            <p className="mx-auto mt-1 max-w-sm text-sm text-bodytext">
              Eligibility comes from households the PHN has officially received.
              Once household records are received, eligible members appear here automatically.
            </p>
            {isPhn && (
              <Button variant="outline" className="mx-auto mt-4" onClick={() => navigate('/submissions')}>
                Open Submissions
              </Button>
            )}
          </div>
        </div>
      ) : (
        <div id="eligibility-panel" role="tabpanel" aria-labelledby={`eligibility-tab-${type}`}>
          <div className="mt-4 max-w-sm">
            <StatCard
              label={TILE_LABELS[type]}
              value={summary?.total ?? '—'}
              hint="From PHN-received households"
              tint="bg-lightprimary text-primary"
            />
          </div>

          <div className="mb-3 mt-4 flex flex-wrap gap-2">
            <select className={inputCls} style={{ maxWidth: 260 }} value={barangayId} onChange={(e) => { setBarangayId(e.target.value); setPage(1) }} aria-label="Barangay">
              <option value="">All barangays</option>
              {(barangays || []).map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </select>
            <input
              className={inputCls}
              style={{ maxWidth: 160 }}
              placeholder="Purok…"
              value={purokInput}
              onChange={(e) => setPurokInput(e.target.value)}
              onBlur={commitPurok}
              onKeyDown={(e) => { if (e.key === 'Enter') commitPurok() }}
              aria-label="Purok"
            />
            <input
              className={inputCls}
              style={{ maxWidth: 260 }}
              placeholder="Search name…"
              value={searchInput}
              onChange={(e) => setSearchInput(e.target.value)}
              aria-label="Search"
            />
            {hasFilters && (
              <Button variant="outline" aria-label="Reset filters" onClick={resetFilters}>Reset filters</Button>
            )}
            {!isLoading && <Updating fetching={isFetching} />}
          </div>

          <DataTable
            loading={isLoading}
            error={isError}
            onRetry={() => refetch()}
            emptyTitle="No eligible members found — only members of PHN-received households appear here. Try clearing a filter."
            columns={[
              { key: 'first_name', label: 'First' },
              { key: 'last_name', label: 'Last' },
              { key: 'age', label: 'Age', render: ageCell(type) },
              { key: 'birth_date', label: 'Birth', render: (r) => String(r.birth_date || '').slice(0, 10) },
              { key: 'barangay', label: 'Barangay', render: (r) => r.household?.family?.barangay?.name || '—' },
              { key: 'purok', label: 'Purok', render: (r) => r.household?.family?.purok || '—' },
              { key: 'household', label: 'Household', render: (r) => r.household?.household_name || '—' },
            ]}
            rows={rows}
          />

          {total > 0 && lastPage > 1 && (
            <div className="mt-3 flex items-center justify-between text-xs text-bodytext">
              <span>Page {data.current_page} of {lastPage} · {total} member{total === 1 ? '' : 's'}</span>
              <span className="flex gap-1.5">
                <button disabled={page <= 1} onClick={() => setPage((p) => Math.max(1, p - 1))} className="rounded-md border border-ld px-2.5 py-1 disabled:opacity-40">Previous</button>
                <button disabled={page >= lastPage} onClick={() => setPage((p) => p + 1)} className="rounded-md border border-ld px-2.5 py-1 disabled:opacity-40">Next</button>
              </span>
            </div>
          )}
        </div>
      )}
    </div>
  )
}
