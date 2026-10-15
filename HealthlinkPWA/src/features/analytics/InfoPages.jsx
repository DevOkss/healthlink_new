import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { BarChart3, FileText, Download, Clock } from 'lucide-react'
import api from '../../services/api'
import { PageHeader, Card, StatCard, Spinner, Button, Updating } from '../../components/ui/ui'
import { inputCls } from '../../lib/form'
import { useToast } from '../../components/ui/Toaster'

export function AnalyticsPage() {
  const [year, setYear] = useState(new Date().getFullYear())
  const [barangayId, setBarangayId] = useState('')
  const [clusterId, setClusterId] = useState('')
  const [purok, setPurok] = useState('')
  const [officialOnly, setOfficialOnly] = useState(true)
  const { data: barangays } = useQuery({ queryKey: ['barangays'], queryFn: async () => (await api.get('/barangays')).data.data })
  const { data: clusters } = useQuery({ queryKey: ['clusters'], queryFn: async () => (await api.get('/clusters')).data.data })
  const { data, isLoading, isFetching, isError, refetch } = useQuery({
    queryKey: ['analytics', year, barangayId, clusterId, purok, officialOnly],
    queryFn: async () => (await api.get('/analytics/summary', {
      params: {
        calendar_year: year,
        barangay_id: barangayId || undefined,
        cluster_id: clusterId || undefined,
        purok: purok || undefined,
        official: officialOnly ? 1 : 0,
      },
    })).data.data,
  })
  const years = [new Date().getFullYear() + 1, new Date().getFullYear(), new Date().getFullYear() - 1, new Date().getFullYear() - 2]
  if (isLoading) return <p className="flex items-center gap-2 rounded-xl border border-ld bg-white p-10 text-sm text-bodytext"><Spinner /> Loading analytics…</p>
  if (isError) {
    return (
      <div>
        <PageHeader
          title="Analytics"
          subtitle="Coverage scoped to your assignment. Filter by year, cluster, barangay, or purok."
          crumbs="Home / Analytics"
          icon={BarChart3}
        />
        <div className="rounded-xl border border-ld bg-white p-10 text-center">
          <p className="font-medium text-slate-800">Could not load analytics</p>
          <p className="mx-auto mt-1 max-w-sm text-sm text-bodytext">
            {!navigator.onLine ? 'You appear to be offline. Reconnect and try again.' : 'The server could not be reached.'}
          </p>
          <Button size="sm" className="mx-auto mt-4" onClick={() => refetch()}>Try again</Button>
        </div>
      </div>
    )
  }
  return (
    <div>
      <PageHeader
        title="Analytics"
        subtitle="Coverage scoped to your assignment. Filter by year, cluster, barangay, or purok."
        crumbs="Home / Analytics"
        icon={BarChart3}
      />
      <div className="mb-4 flex flex-wrap gap-2">
        <select className={inputCls} style={{ maxWidth: 130 }} value={year} onChange={(e) => setYear(+e.target.value)} aria-label="Calendar year">
          {years.map((y) => <option key={y} value={y}>{y}</option>)}
        </select>
        <select className={inputCls} style={{ maxWidth: 220 }} value={clusterId} onChange={(e) => setClusterId(e.target.value)} aria-label="Cluster">
          <option value="">All clusters</option>
          {(clusters || []).map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
        </select>
        <select className={inputCls} style={{ maxWidth: 260 }} value={barangayId} onChange={(e) => setBarangayId(e.target.value)} aria-label="Barangay">
          <option value="">All barangays</option>
          {(barangays || []).filter((b) => !clusterId || String(b.cluster_id) === String(clusterId)).map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
        </select>
        <input className={inputCls} style={{ maxWidth: 160 }} placeholder="Purok…" value={purok} onChange={(e) => setPurok(e.target.value)} aria-label="Purok" />
        <label className="flex items-center gap-2 rounded-lg border border-ld px-3 text-sm text-slate-700">
          <input type="checkbox" checked={officialOnly} onChange={(e) => setOfficialOnly(e.target.checked)} className="accent-teal-700" />
          Official only <span className="text-xs text-bodytext">(PHN-received)</span>
        </label>
        <Updating fetching={!isLoading && isFetching} />
      </div>
      <div className="grid gap-6 sm:grid-cols-2 lg:grid-cols-4">
        <StatCard label="Families" value={data?.families ?? 0} tint="bg-lightprimary text-primary" />
        <StatCard label="Members" value={data?.members ?? 0} tint="bg-lightsecondary text-sky-700" />
        <StatCard label="Deworming doses" value={data?.deworming_doses ?? 0} tint="bg-violet-50 text-violet-700" />
        <StatCard label="Vitamin A doses" value={data?.vitamin_a_doses ?? 0} tint="bg-lightwarning text-amber-700" />
        <StatCard label="FP users" value={data?.fp_users ?? 0} tint="bg-lightsuccess text-emerald-700" />
        <StatCard label="FP non-users" value={data?.fp_non_users ?? 0} tint="bg-slate-100 text-slate-600" />
        <Card><p className="text-xs text-bodytext">Water sanitation</p><pre className="mt-1 text-xs text-slate-700">{JSON.stringify(data?.water || {}, null, 1)}</pre></Card>
      </div>
    </div>
  )
}

export function ReportsPage() {
  const qc = useQueryClient()
  const toast = useToast()
  const base = import.meta.env.VITE_API_URL
  const token = localStorage.getItem('healthlink_token')
  const [year, setYear] = useState(new Date().getFullYear())
  const [clusterId, setClusterId] = useState('')
  const [barangayId, setBarangayId] = useState('')
  const [purok, setPurok] = useState('')
  const [busy, setBusy] = useState(null)
  const { data: clusters } = useQuery({ queryKey: ['clusters'], queryFn: async () => (await api.get('/clusters')).data.data })
  const { data: barangays } = useQuery({ queryKey: ['barangays'], queryFn: async () => (await api.get('/barangays')).data.data })

  const qs = new URLSearchParams({
    calendar_year: year,
    ...(clusterId && { cluster_id: clusterId }),
    ...(barangayId && { barangay_id: barangayId }),
    ...(purok && { purok }),
  }).toString()

  const downloadNow = async (kind) => {
    setBusy(kind)
    try {
      const res = await fetch(`${base}/reports/${kind}?${qs}`, { headers: { Authorization: `Bearer ${token}` } })
      if (!res.ok) throw new Error('Download failed')
      const blob = await res.blob()
      const url = URL.createObjectURL(blob)
      const a = document.createElement('a')
      a.href = url
      a.download = `healthlink-official-${year}.${kind === 'excel' ? 'xlsx' : 'pdf'}`
      a.click()
      URL.revokeObjectURL(url)
      toast.success(`${kind === 'excel' ? 'Excel' : 'PDF'} report downloaded.`)
    } catch {
      toast.error('Download failed. Try queuing it in the background instead.')
    } finally { setBusy(null) }
  }

  const queueBg = useMutation({
    mutationFn: async (format) => (await api.post('/reports/queue', {
      format, calendar_year: year,
      cluster_id: clusterId || undefined, barangay_id: barangayId || undefined, purok: purok || undefined,
    })).data,
    onSuccess: (res) => {
      qc.invalidateQueries({ queryKey: ['notifications'] })
      toast.success(`${res?.message || 'Report queued.'} Watch the notification bell.`)
    },
    onError: (e) => toast.error(e.response?.data?.message || 'Failed to queue report.'),
  })

  return (
    <div>
      <PageHeader
        title="Reports"
        subtitle="Official (PHN-received) records only. Large reports run in the background — completion arrives as a notification."
        icon={FileText}
        crumbs="Home / Reports"
      />
      <Card>
        <div className="flex flex-wrap gap-2">
          <input className={inputCls} style={{ maxWidth: 130 }} type="number" value={year} onChange={(e) => setYear(+e.target.value)} aria-label="Calendar year" />
          <select className={inputCls} style={{ maxWidth: 220 }} value={clusterId} onChange={(e) => setClusterId(e.target.value)} aria-label="Cluster">
            <option value="">All clusters</option>
            {(clusters || []).map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
          </select>
          <select className={inputCls} style={{ maxWidth: 260 }} value={barangayId} onChange={(e) => setBarangayId(e.target.value)} aria-label="Barangay">
            <option value="">All barangays</option>
            {(barangays || []).filter((b) => !clusterId || String(b.cluster_id) === String(clusterId)).map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
          </select>
          <input className={inputCls} style={{ maxWidth: 160 }} placeholder="Purok…" value={purok} onChange={(e) => setPurok(e.target.value)} aria-label="Purok" />
        </div>
        <div className="mt-4 flex flex-wrap gap-2">
          <Button size="sm" disabled={busy} onClick={() => downloadNow('excel')}>
            {busy === 'excel' ? <Spinner className="text-white" /> : <Download size={15} />} Excel now
          </Button>
          <Button size="sm" variant="outline" disabled={busy} onClick={() => downloadNow('pdf')}>
            {busy === 'pdf' ? <Spinner /> : <Download size={15} />} PDF now
          </Button>
          <Button size="sm" variant="secondary" disabled={queueBg.isPending} onClick={() => queueBg.mutate('excel')}>
            {queueBg.isPending ? <Spinner /> : <Clock size={15} />} Queue Excel in background
          </Button>
          <Button size="sm" variant="secondary" disabled={queueBg.isPending} onClick={() => queueBg.mutate('pdf')}>
            {queueBg.isPending ? <Spinner /> : <Clock size={15} />} Queue PDF in background
          </Button>
        </div>
      </Card>
    </div>
  )
}

export function ServicePlaceholder({ title, hint }) {
  return <div className="rounded-xl border border-dashed bg-white p-8 text-center text-slate-500"><h2 className="font-semibold text-slate-800">{title}</h2><p className="text-sm">{hint || 'Use Members list → API /deworming?type=... with eligibility enforced server-side. Full form UI next iteration.'}</p></div>
}
