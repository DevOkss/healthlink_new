import { useQuery } from '@tanstack/react-query'
import {
  Home, Users, ClipboardList, BadgeCheck, Network, MapPin,
  UserCheck, Send, RotateCcw, Hourglass, LayoutDashboard,
  CloudOff, RefreshCw, Syringe, Pill, HeartHandshake, Venus,
} from 'lucide-react'
import api from '../services/api'
import { PageHeader, StatCard, Badge, Card, Spinner, Updating, Button } from '../components/ui/ui'
import { DataTable } from '../components/tables/DataTable'
import { BarChartCard, PieChartCard, CoverageChart } from '../components/charts/DashboardCharts'
import { useAuth } from '../services/auth'
import { roleSlug } from '../lib/role'
import { pendingCount, lastSync } from '../services/db'
import { useEffect, useState } from 'react'
import { inputCls } from '../lib/form'

function YearSelect({ year, setYear }) {
  const years = [new Date().getFullYear() + 1, new Date().getFullYear(), new Date().getFullYear() - 1, new Date().getFullYear() - 2]
  return (
    <select className={inputCls} style={{ maxWidth: 140 }} value={year} onChange={(e) => setYear(+e.target.value)} aria-label="Calendar year">
      {years.map((y) => <option key={y} value={y}>{y}</option>)}
    </select>
  )
}

function useOffline() {
  const [offline, setOffline] = useState({ pending: 0, last: null })
  useEffect(() => {
    let alive = true
    const load = async () => {
      const pending = await pendingCount()
      const last = await lastSync()
      if (alive) setOffline({ pending, last })
    }
    load()
    const t = setInterval(load, 8000)
    return () => { alive = false; clearInterval(t) }
  }, [])
  return offline
}

function AdminDashboard({ data, analytics }) {
  const t = data?.totals || {}
  const roles = [
    { id: 'bhw', role: 'BHW', users: t.bhw ?? 0 },
    { id: 'bhw-head', role: 'BHW Head', users: t.bhwHead ?? 0 },
    { id: 'rhm', role: 'RHM', users: t.rhm ?? 0 },
    { id: 'rhm-head', role: 'RHM Head', users: t.rhmHead ?? 0 },
    { id: 'phn', role: 'PHN', users: t.phn ?? 0 },
  ]
  const total = t.users || 0
  return (
    <>
      <div className="grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
        <StatCard label="BHWs" value={t.bhw ?? '—'} icon={Users} tint="bg-lightprimary text-primary" />
        <StatCard label="BHW Heads" value={t.bhwHead ?? '—'} icon={UserCheck} tint="bg-lightsecondary text-sky-700" />
        <StatCard label="RHMs" value={t.rhm ?? '—'} icon={Users} tint="bg-violet-50 text-violet-700" />
        <StatCard label="RHM Heads" value={t.rhmHead ?? '—'} icon={UserCheck} tint="bg-lightwarning text-amber-700" />
        <StatCard label="PHNs" value={t.phn ?? '—'} icon={BadgeCheck} tint="bg-lightsuccess text-emerald-700" />
        <StatCard label="Total users" value={t.users ?? '—'} icon={Users} tint="bg-slate-100 text-slate-600" />
        <StatCard label="Clusters" value={data?.clusters ?? '—'} icon={Network} tint="bg-lightprimary text-primary" />
        <StatCard label="Barangays" value={data?.barangays ?? '—'} icon={MapPin} tint="bg-lightsecondary text-sky-700" />
        <StatCard label="Pending submissions" value={data?.pendingSubmissions ?? '—'} icon={Hourglass} tint="bg-lightwarning text-amber-700" />
        <CoverageCards a={analytics} />
      </div>
      <div className="mt-6 grid gap-6 lg:grid-cols-2">
        <PieChartCard title="Users by role" subtitle="All active and inactive accounts" data={roles} nameKey="role" valueKey="users" />
        <CoverageChart analytics={analytics} title="Official coverage" />
      </div>
      <h3 className="card-title mb-3 mt-6">Role distribution</h3>
      <DataTable
        emptyTitle="No accounts yet"
        initialSort="role"
        columns={[
          { key: 'role', label: 'Role' },
          { key: 'users', label: 'Accounts' },
          { key: 'pct', label: 'Share', render: (r) => `${total ? Math.round((r.users / total) * 100) : 0}%` },
        ]}
        rows={roles.map((r) => ({ ...r, pct: r.users }))}
      />
    </>
  )
}

function BhwDashboard({ data, offline, analytics }) {
  const r = data?.records || {}
  const assignment = (data?.assignment?.barangays || []).map((b) => `${b.name}${b.pivot?.purok ? ` · ${b.pivot.purok}` : ''}`).join('; ')
  const status = [
    { name: 'Draft', value: r.draft ?? 0 },
    { name: 'Pending', value: r.submitted ?? 0 },
    { name: 'Returned', value: r.returned ?? 0 },
    { name: 'Approved', value: r.approved ?? 0 },
  ]
  return (
    <>
      <Card>
        <p className="text-xs text-bodytext">Assigned barangay and purok</p>
        <p className="mt-1 font-medium text-slate-900">{assignment || (data?.assignment?.puroks || []).join(', ') || '—'}</p>
      </Card>
      <div className="mt-6 grid gap-6 sm:grid-cols-2 lg:grid-cols-4">
        <StatCard label="Families" value={data?.households ?? '—'} icon={Home} tint="bg-lightprimary text-primary" />
        <StatCard label="Draft records" value={r.draft ?? 0} icon={ClipboardList} tint="bg-slate-100 text-slate-600" />
        <StatCard label="Pending review" value={r.submitted ?? 0} icon={Hourglass} tint="bg-lightwarning text-amber-700" />
        <StatCard label="Returned" value={r.returned ?? 0} icon={RotateCcw} tint="bg-lighterror text-error" />
        <StatCard label="Approved" value={r.approved ?? 0} icon={BadgeCheck} tint="bg-lightsuccess text-emerald-700" />
        <StatCard label="Unsynchronized records" value={offline.pending} icon={Send} tint="bg-lightwarning text-amber-700" />
        <StatCard label="Last synchronization" value={offline.last ? new Date(offline.last).toLocaleDateString() : 'Never'} hint={offline.last ? new Date(offline.last).toLocaleTimeString() : ''} icon={BadgeCheck} tint="bg-lightprimary text-primary" />
        <CoverageCards a={analytics} skip={['households']} />
      </div>
      <div className="mt-6 grid gap-6 lg:grid-cols-2">
        <BarChartCard title="My submission status" data={status} angle={15} />
        <CoverageChart analytics={analytics} title="My coverage" />
      </div>
      <h3 className="card-title mb-3 mt-6">Coverage summary</h3>
      <CoverageTable a={analytics} />
    </>
  )
}

function BhwHeadDashboard({ data, analytics }) {
  const s = data?.submissions || {}
  const status = [
    { name: 'Pending', value: s.pending ?? 0 },
    { name: 'Returned', value: s.returned ?? 0 },
    { name: 'Approved', value: s.approved ?? 0 },
    { name: 'Forwarded', value: s.forwarded ?? 0 },
  ]
  return (
    <>
      <div className="grid gap-6 sm:grid-cols-2 lg:grid-cols-4">
        <StatCard label="BHW members" value={data?.bhwMembers?.length ?? 0} icon={Users} tint="bg-lightprimary text-primary" />
        <StatCard label="Pending submissions" value={s.pending ?? 0} icon={Hourglass} tint="bg-lightwarning text-amber-700" />
        <StatCard label="Returned" value={s.returned ?? 0} icon={RotateCcw} tint="bg-lighterror text-error" />
        <StatCard label="Approved" value={s.approved ?? 0} icon={BadgeCheck} tint="bg-lightsuccess text-emerald-700" />
        <CoverageCards a={analytics} />
      </div>
      <div className="mt-6 grid gap-6 lg:grid-cols-2">
        <BarChartCard title="Households per barangay" subtitle="Selected calendar year" data={data?.barangayStats || []} xKey="name" bars={[{ key: 'households_count', label: 'Households', color: '#0f766e' }]} angle={20} />
        <BarChartCard title="Submission status" data={status} angle={15} />
      </div>
      <div className="mt-6 grid gap-6 lg:grid-cols-2">
        <div>
          <h3 className="card-title mb-3">BHW members</h3>
          <DataTable
            emptyTitle="No BHW members yet"
            columns={[
              { key: 'name', label: 'Name' },
              { key: 'assign', label: 'Assignment', render: (r) => r.barangays?.map((b) => `${b.name}${b.pivot?.purok ? ` · ${b.pivot.purok}` : ''}`).join('; ') || '—' },
              { key: 'is_active', label: 'Status', render: (r) => <Badge tone={r.is_active ? 'green' : 'red'}>{r.is_active ? 'Active' : 'Inactive'}</Badge> },
            ]}
            rows={data?.bhwMembers || []}
          />
        </div>
        <div>
          <h3 className="card-title mb-3">Barangay statistics</h3>
          <DataTable
            emptyTitle="No barangay data"
            columns={[
              { key: 'name', label: 'Barangay' },
              { key: 'families_count', label: 'Households' },
            ]}
            rows={data?.barangayStats || []}
          />
        </div>
      </div>
    </>
  )
}

function RhmDashboard({ data, isHead, analytics }) {
  const status = [
    { name: 'For review', value: data?.pendingHeadSubmissions ?? 0 },
    { name: 'Returned', value: data?.returned ?? 0 },
    { name: 'Approved', value: data?.approved ?? 0 },
    { name: 'Forwarded', value: data?.forwardedToPhn ?? 0 },
  ]
  return (
    <>
      <div className="grid gap-6 sm:grid-cols-2 lg:grid-cols-4">
        <StatCard label="Pending BHW Head submissions" value={data?.pendingHeadSubmissions ?? 0} icon={Hourglass} tint="bg-lightwarning text-amber-700" />
        <StatCard label="Returned" value={data?.returned ?? 0} icon={RotateCcw} tint="bg-lighterror text-error" />
        <StatCard label="Approved" value={data?.approved ?? 0} icon={BadgeCheck} tint="bg-lightsuccess text-emerald-700" />
        <StatCard label="Forwarded to PHN" value={data?.forwardedToPhn ?? 0} icon={Send} tint="bg-lightsecondary text-sky-700" />
        <CoverageCards a={analytics} />
      </div>
      <div className="mt-6 grid gap-6 lg:grid-cols-2">
        <BarChartCard title="Barangays per cluster" data={data?.clusterStats || []} xKey="name" bars={[{ key: 'barangays_count', label: 'Barangays', color: '#0284c7' }]} angle={20} />
        <BarChartCard title="Submission status" data={status} angle={15} />
      </div>
      <div className="mt-6 grid gap-6 lg:grid-cols-2">
        <div>
          <h3 className="card-title mb-3">Cluster statistics</h3>
          <DataTable
            emptyTitle="No cluster data"
            columns={[
              { key: 'name', label: 'Cluster' },
              { key: 'barangays_count', label: 'Barangays' },
            ]}
            rows={data?.clusterStats || []}
          />
        </div>
        {isHead && (
          <div>
            <h3 className="card-title mb-3">RHM members</h3>
            <DataTable
              emptyTitle="No RHM members yet"
              columns={[
                { key: 'name', label: 'Name' },
                { key: 'assign', label: 'Clusters', render: (r) => r.clusters?.map((c) => c.name).join('; ') || '—' },
                { key: 'is_active', label: 'Status', render: (r) => <Badge tone={r.is_active ? 'green' : 'red'}>{r.is_active ? 'Active' : 'Inactive'}</Badge> },
              ]}
              rows={data?.rhmMembers || []}
            />
          </div>
        )}
      </div>
    </>
  )
}

function PhnDashboard({ data, analytics }) {
  const typeLabels = {
    household: 'Household', family: 'Family', member: 'Family Member',
    deworming: 'Deworming', vitamin_a: 'Vitamin A', family_planning: 'Family Planning',
  }
  const byType = Object.entries(data?.receivedByType || {})
    .map(([key, value]) => ({ name: typeLabels[key] || key, value }))
  return (
    <>
      <div className="grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
        <StatCard label="Received submissions" value={data?.receivedSubmissions ?? 0} icon={ClipboardList} tint="bg-lightsuccess text-emerald-700" />
        <CoverageCards a={analytics} />
      </div>
      <div className="mt-6 grid gap-6 lg:grid-cols-2">
        <BarChartCard title="Received by record type" subtitle="Selected calendar year" data={byType} angle={20} />
        <CoverageChart analytics={analytics} title="Official coverage" />
      </div>
      <h3 className="card-title mb-3 mt-6">Coverage summary</h3>
      <CoverageTable a={analytics} />
      <h3 className="card-title mb-3 mt-6">Recently received</h3>
      <DataTable
        emptyTitle="No received submissions yet"
        columns={[
          { key: 'id', label: 'ID' },
          { key: 'submission_type', label: 'Type' },
          { key: 'submitter', label: 'Submitted by', render: (r) => r.submitter?.name || '—' },
          { key: 'received_at', label: 'Received', render: (r) => r.received_at ? new Date(r.received_at).toLocaleString() : '—' },
        ]}
        rows={data?.recentReceived || []}
      />
    </>
  )
}

// Coverage cards merged into the role dashboards. Each role skips the figures
// it already renders, so no number appears twice on the page.
function CoverageCards({ a, skip = [] }) {
  const items = [
    ['households', 'Households', a?.households, Home, 'bg-lightprimary text-primary'],
    ['members', 'People in Barangay', a?.members, Users, 'bg-lightsecondary text-sky-700'],
    ['deworming', 'Deworming Eligible', a?.deworming_eligible, Syringe, 'bg-violet-50 text-violet-700'],
    ['vitamin_a', 'Vitamin A Eligible', a?.vitamin_a_eligible, Pill, 'bg-lightwarning text-amber-700'],
    ['wra', 'WRA', a?.wra, Venus, 'bg-amber-50 text-amber-700'],
    ['family_planning', 'Family Planning', a?.family_planning, HeartHandshake, 'bg-lightsuccess text-emerald-700'],
  ]
  return items
    .filter(([key]) => !skip.includes(key))
    .map(([key, label, value, Icon, tint]) => (
      <StatCard key={key} label={label} value={value ?? '—'} icon={Icon} tint={tint} />
    ))
}

function CoverageTable({ a, skip = [] }) {
  const rows = [
    { id: 'households', indicator: 'Households', count: a?.households ?? 0 },
    { id: 'members', indicator: 'People in Barangay', count: a?.members ?? 0 },
    { id: 'deworming', indicator: 'Deworming eligible', count: a?.deworming_eligible ?? 0 },
    { id: 'vitamin_a', indicator: 'Vitamin A eligible', count: a?.vitamin_a_eligible ?? 0 },
    { id: 'wra', indicator: 'Women of reproductive age', count: a?.wra ?? 0 },
    { id: 'family_planning', indicator: 'Family planning users', count: a?.family_planning ?? 0 },
  ].filter((r) => !skip.includes(r.id))
  return (
    <DataTable
      emptyTitle="No coverage data yet"
      initialSort="indicator"
      columns={[
        { key: 'indicator', label: 'Indicator' },
        { key: 'count', label: 'Count' },
      ]}
      rows={rows}
    />
  )
}

export function DashboardPage() {
  const { user } = useAuth()
  const slug = roleSlug(user)
  const offline = useOffline()
  const [year, setYear] = useState(new Date().getFullYear())
  const { data, isLoading, isFetching, isError, refetch } = useQuery({
    queryKey: ['dashboard', year],
    queryFn: async () => (await api.get('/dashboard', { params: { calendar_year: year } })).data.data,
    retry: false,
  })
  // Coverage figures formerly on /analytics, merged into each role's cards.
  const { data: analytics } = useQuery({
    queryKey: ['analytics-summary', year],
    queryFn: async () => (await api.get('/analytics/summary', { params: { calendar_year: year } })).data.data,
    retry: false,
  })
  const firstName = user?.name?.split(' ')[0] || 'ka-health'
  return (
    <div>
      <PageHeader
        title={`Welcome, ${firstName}!`}
        subtitle="Here's what's happening across your assigned areas today."
        crumbs="Home / Dashboard"
        icon={LayoutDashboard}
        actions={<><Updating fetching={!isLoading && isFetching} /><YearSelect year={year} setYear={setYear} /></>}
      />
      {isLoading && <p className="flex items-center gap-2 rounded-xl border border-ld bg-white p-10 text-sm text-bodytext"><Spinner /> Loading dashboard…</p>}
      {!isLoading && isError && (
        <div className="rounded-xl border border-ld bg-white p-10 text-center">
          <CloudOff size={28} className="mx-auto text-bodytext" />
          <p className="mt-2 font-medium text-slate-800">Could not load dashboard</p>
          <p className="mx-auto mt-1 max-w-sm text-sm text-bodytext">
            {!navigator.onLine ? 'You appear to be offline. Reconnect and try again.' : 'The server could not be reached.'}
          </p>
          <Button size="sm" className="mx-auto mt-4" onClick={() => refetch()}><RefreshCw size={15} /> Try again</Button>
        </div>
      )}
      {!isLoading && !isError && slug === 'admin' && <AdminDashboard data={data} analytics={analytics} />}
      {!isLoading && !isError && slug === 'bhw' && <BhwDashboard data={data} offline={offline} analytics={analytics} />}
      {!isLoading && !isError && slug === 'bhw-head' && <BhwHeadDashboard data={data} analytics={analytics} />}
      {!isLoading && !isError && (slug === 'rhm' || slug === 'rhm-head') && <RhmDashboard data={data} isHead={slug === 'rhm-head'} analytics={analytics} />}
      {!isLoading && !isError && slug === 'phn' && <PhnDashboard data={data} analytics={analytics} />}
    </div>
  )
}
