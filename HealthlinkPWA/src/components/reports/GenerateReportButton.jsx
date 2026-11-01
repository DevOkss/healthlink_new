import { useMemo, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { FileSpreadsheet } from 'lucide-react'
import api from '../../services/api'
import { Button, Spinner } from '../ui/ui'
import { MultiSelect } from '../ui/MultiSelect'
import { Modal, Field } from '../modals/Modal'
import { useModal } from '../modals/useModal'
import { inputCls } from '../../lib/form'
import { useAuth } from '../../services/auth'
import { roleSlug } from '../../lib/role'
import { downloadReport } from '../../lib/downloadReport'
import { useToast } from '../ui/Toaster'

const KINDS = {
  household: {
    title: 'Generate Household Report',
    reports: [
      { value: 'household', label: 'Household Survey' },
      { value: 'masterlist', label: 'Masterlist' },
    ],
  },
  family_planning: {
    title: 'Generate Family Planning Report',
    reports: [{ value: 'family_planning', label: 'Family Planning' }],
    status: true,
  },
  wra: {
    title: 'Generate WRA Report',
    reports: [{ value: 'wra', label: 'WRA' }],
    status: true,
  },
  deworming: {
    title: 'Generate Deworming Report',
    reports: [{ value: 'eligible_members', label: 'Deworming' }],
    service: 'deworming',
    period: true,
  },
  vitamin_a: {
    title: 'Generate Vitamin A Report',
    reports: [{ value: 'eligible_members', label: 'Vitamin A' }],
    service: 'vitamin_a',
    period: true,
  },
}

const yearOptions = () => [
  new Date().getFullYear() + 1,
  new Date().getFullYear(),
  new Date().getFullYear() - 1,
  new Date().getFullYear() - 2,
]

export function GenerateReportButton({ kind, defaultYear, defaultBarangayIds = [], defaultStatus = '', defaultPeriod = '', label = 'Generate Report' }) {
  const cfg = KINDS[kind]
  const modal = useModal()
  const toast = useToast()
  const { user } = useAuth()
  const slug = roleSlug(user)

  const [year, setYear] = useState(String(defaultYear || new Date().getFullYear()))
  const [barangayIds, setBarangayIds] = useState([])
  const [status, setStatus] = useState(defaultStatus)
  const [period, setPeriod] = useState(defaultPeriod)
  const [report, setReport] = useState(cfg.reports[0].value)
  const [format, setFormat] = useState('excel')
  const [busy, setBusy] = useState(false)

  const { data: allBarangays } = useQuery({
    queryKey: ['barangays'],
    queryFn: async () => (await api.get('/barangays')).data.data,
  })

  const barangays = useMemo(() => {
    const all = allBarangays || []
    if (['admin', 'phn'].includes(slug)) return all
    if (['bhw', 'bhw-head'].includes(slug)) {
      const ids = new Set((user?.barangays || []).map((b) => Number(b.id)))
      return all.filter((b) => ids.has(Number(b.id)))
    }
    if (['rhm', 'rhm-head'].includes(slug)) {
      const ids = new Set((user?.clusters || []).map((c) => Number(c.id)))
      return all.filter((b) => ids.has(Number(b.cluster_id)))
    }
    return []
  }, [allBarangays, slug, user])

  // RHM and PHN cover several barangays at once; BHW and BHW Head do not.
  const multiBarangay = ['rhm', 'rhm-head', 'phn', 'admin'].includes(slug)
  // A single visible barangay is the whole scope, so it selects itself without
  // needing a state update after the options arrive.
  const pickedBarangays = barangayIds.length
    ? barangayIds
    : (barangays.length === 1 ? [String(barangays[0].id)] : [])

  const openModal = () => {
    setYear(String(defaultYear || new Date().getFullYear()))
    setBarangayIds(defaultBarangayIds.map(String))
    setStatus(defaultStatus || '')
    setPeriod(defaultPeriod || '')
    setReport(cfg.reports[0].value)
    setFormat('excel')
    modal.openModal()
  }

  const generate = async () => {
    if (!pickedBarangays.length) { toast.error('Select at least one barangay.'); return }
    setBusy(true)
    try {
      const name = await downloadReport(report, format, {
        calendar_year: year || undefined,
        barangay_ids: pickedBarangays.join(','),
        ...(cfg.status && status ? { status } : {}),
        ...(cfg.period && period ? { round: period } : {}),
        ...(cfg.service ? { service: cfg.service } : {}),
      })
      toast.success(`Downloaded ${name}`)
      modal.close()
    } catch (e) {
      const body = e.response?.data
      const msg = (body && typeof body === 'object' && (body.message || body.error)) || e.response?.statusText || e.message
      toast.error(msg || 'Export failed.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <>
      <Button type="button" variant="outline" onClick={openModal}>
        <FileSpreadsheet size={14} /> {label}
      </Button>

      <Modal
        open={modal.open}
        onClose={modal.close}
        title={cfg.title}
        actions={<>
          <Button type="button" variant="outline" onClick={modal.close} disabled={busy}>Cancel</Button>
          <Button type="button" onClick={generate} disabled={busy || !pickedBarangays.length || (cfg.period && !period)}>
            {busy ? <><Spinner className="text-white" /> Generating…</> : `Download ${format === 'excel' ? 'Excel' : 'PDF'}`}
          </Button>
        </>}
      >
        <div className="space-y-4">
          <Field label="Calendar Year">
            <select className={inputCls} value={year} onChange={(e) => setYear(e.target.value)} aria-label="Calendar year">
              {yearOptions().map((y) => <option key={y} value={y}>{y}</option>)}
            </select>
          </Field>

          {cfg.status && (
            <Field label="Status">
              <select className={inputCls} value={status} onChange={(e) => setStatus(e.target.value)} aria-label="Family planning status">
                <option value="">All statuses</option>
                <option value="User">User</option>
                <option value="Non-user">Non-user</option>
              </select>
            </Field>
          )}

          {cfg.period && (
            <Field label="Period">
              <select className={inputCls} value={period} onChange={(e) => setPeriod(e.target.value)} aria-label="Period">
                <option value="">Select period…</option>
                <option value="1">January - June</option>
                <option value="2">July - December</option>
              </select>
            </Field>
          )}

          <Field label={multiBarangay ? 'Barangays' : 'Barangay'}>
            {multiBarangay ? (
              <MultiSelect
                options={barangays.map((b) => ({ id: b.id, label: b.name }))}
                value={pickedBarangays}
                onChange={(ids) => setBarangayIds(ids.map(String))}
                allLabel="Select barangays…"
                ariaLabel="Barangays"
                maxWidth="100%"
                searchable
              />
            ) : (
              <select className={inputCls} value={pickedBarangays[0] || ''} onChange={(e) => setBarangayIds(e.target.value ? [e.target.value] : [])} aria-label="Barangay">
                <option value="">Select barangay…</option>
                {barangays.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
              </select>
            )}
          </Field>

          <Field label="Format">
            <select className={inputCls} value={format} onChange={(e) => setFormat(e.target.value)} aria-label="File format">
              <option value="excel">Excel (.xlsx)</option>
              <option value="pdf">PDF (.pdf)</option>
            </select>
          </Field>

          {cfg.reports.length > 1 && (
            <Field label="Report">
              <select className={inputCls} value={report} onChange={(e) => setReport(e.target.value)} aria-label="Report type">
                {cfg.reports.map((r) => <option key={r.value} value={r.value}>{r.label}</option>)}
              </select>
            </Field>
          )}
        </div>
      </Modal>
    </>
  )
}
