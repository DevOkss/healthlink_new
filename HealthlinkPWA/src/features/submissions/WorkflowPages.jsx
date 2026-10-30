import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { ClipboardList, History, CheckCircle2, CircleDot, RotateCcw, ChevronDown, ChevronRight } from 'lucide-react'
import api from '../../services/api'
import { PageHeader, Badge, Button, Spinner, Updating } from '../../components/ui/ui'
import { DataTable } from '../../components/tables/DataTable'
import { Modal, Field } from '../../components/modals/Modal'
import { useModal } from '../../components/modals/useModal'
import { inputCls } from '../../lib/form'
import { useToast } from '../../components/ui/Toaster'
import { useAuth } from '../../services/auth'
import { roleSlug } from '../../lib/role'

const toneFor = (s) => ({ draft: 'slate', submitted: 'amber', returned: 'red', approved: 'teal', forwarded: 'amber', received: 'green', rejected: 'red' }[s] || 'slate')
// What a submission can be about (§8). Household batches that also carry
// members are stored as 'mixed', so the backend matches on contained records
// too — filtering here shows every household submission either way.
const SUBMISSION_TYPES = [
  { value: 'household', label: 'Household' },
  { value: 'deworming', label: 'Deworming' },
  { value: 'vitamin_a', label: 'Vitamin A' },
  { value: 'family_planning', label: 'Family Planning' },
]
const typeTone = (t) => ({ household: 'teal', member: 'blue', deworming: 'blue', vitamin_a: 'violet', family_planning: 'green' }[t] || 'slate')
// §9 routing chain. A submission walks these desks in order; only PHN receipt
// makes the records official, which is why that is the last step.
const STEPS = [
  { key: 'BHW Head', label: 'BHW Head', hint: 'Checks and forwards' },
  { key: 'RHM', label: 'RHM', hint: 'Validates and forwards' },
  { key: 'PHN', label: 'PHN', hint: 'Receives' },
  { key: 'Completed', label: 'Official', hint: 'PHN-received' },
]
const STAGE_STEP = { 'BHW Head': 0, RHM: 1, PHN: 2, Completed: 3, Rejected: 0 }

// Stage buckets named for the desk the batch is sitting at. Each role only
// ever sees part of the chain — a PHN can never see a "Needs Checking" batch —
// so offering the whole list would just be filters that always come back empty.
const STAGE_OPTIONS = {
  'BHW Head': { key: 'BHW Head', label: 'Needs Checking' },
  RHM: { key: 'RHM', label: 'Forwarded to RHM' },
  PHN: { key: 'PHN', label: 'Forward to PHN' },
  Completed: { key: 'Completed', label: 'Completed — official' },
  Rejected: { key: 'Rejected', label: 'Rejected' },
}
const STAGES_BY_ROLE = {
  admin: ['BHW Head', 'RHM', 'PHN', 'Completed', 'Rejected'],
  // The BHW Head's list covers exactly these three: everything they manage
  // that the PHN has not yet received.
  'bhw-head': ['BHW Head', 'RHM', 'PHN'],
  bhw: ['BHW Head', 'RHM', 'PHN', 'Completed', 'Rejected'],
  rhm: ['RHM', 'PHN', 'Completed'],
  'rhm-head': ['RHM', 'PHN', 'Completed'],
  // The PHN queue is work awaiting receipt — received batches become official
  // records and move to /records, so 'Completed' would always be empty here.
  phn: ['PHN'],
}

// Where the submission currently sits, plus whether the chain was sent back.
// 'forwarded' alone is ambiguous (it is used for both the RHM and PHN desks),
// so current_stage is what decides which one is highlighted. A rejection parks
// at step 0 and never reaches 'Official'.
function progressOf(s) {
  const broken = s.status === 'returned' || s.status === 'rejected'
  const at = broken ? 0 : (STAGE_STEP[s.current_stage] ?? 0)
  const done = s.status === 'received'
  return { at, done, broken }
}
const RECORD_TYPES = [
  { value: 'family', label: 'Families', endpoint: '/families', render: (r) => `${r.family_name} · ${r.purok} · ${r.calendar_year}` },
  { value: 'household', label: 'Households', endpoint: '/households', render: (r) => `${r.household_name} (${r.household_no})` },
  { value: 'member', label: 'Members', endpoint: '/members', render: (r) => `${r.first_name} ${r.last_name} · ${r.birth_date}` },
]

// Horizontal workflow stepper. Filled = reached, outlined = ahead of it.
function StageProgress({ s }) {
  const { at, done, broken } = progressOf(s)
  return (
    <ol className="flex items-stretch gap-1">
      {STEPS.map((step, i) => {
        const reached = done || i < at
        const current = i === at && !done
        const tone = done
          ? 'bg-lightsuccess text-emerald-800'
          : current
            ? (broken ? 'bg-lighterror text-error' : 'bg-lightprimary text-primary')
            : 'bg-slate-100 text-slate-400'
        return (
          <li key={step.key} className="min-w-0 flex-1">
            <div className={`rounded-lg px-2.5 py-2 ${tone}`}>
              <p className="flex items-center gap-1 truncate text-xs font-semibold">
                {reached && !current && <CheckCircle2 size={12} />}
                {current && (broken ? <RotateCcw size={12} /> : <CircleDot size={12} />)}
                {step.label}
              </p>
              <p className="truncate text-[10px] opacity-80">{step.hint}</p>
            </div>
          </li>
        )
      })}
    </ol>
  )
}

// Field list per record type, so a reviewer sees the actual submitted values.
const DETAIL_FIELDS = {
  household: [['household_no', 'Household No.'], ['household_name', 'Household'], ['is_4ps', '4Ps'], ['member_count', 'Members']],
  member: [['last_name', 'Last'], ['first_name', 'First'], ['birth_date', 'Birth'], ['sex', 'Sex'], ['relationship', 'Relationship'], ['civil_status', 'Civil Status'], ['philhealth_id', 'PhilHealth']],
  deworming: [['date_given', 'Date Given'], ['deworming_type', 'Type'], ['quantity', 'Quantity'], ['remarks', 'Remarks']],
  vitamin_a: [['date_given', 'Date Given'], ['quantity', 'Quantity'], ['remarks', 'Remarks']],
  family_planning: [['status', 'Status'], ['is_pregnant', 'Pregnant'], ['method_used', 'Method'], ['education', 'Education'], ['occupation', 'Occupation'], ['number_of_children', 'Children'], ['monthly_income', 'Monthly Income']],
}
const REC_LABEL = { household: 'Household', member: 'Member', deworming: 'Deworming', vitamin_a: 'Vitamin A', family_planning: 'Family Planning' }

// Mirrors the server matrix in SubmissionController@transition. The server is
// still the authority — this only keeps the modal from offering buttons that
// are guaranteed to 403.
// Each desk has one job:
//   BHW        submit / resubmit their own batch
//   BHW Head   the correction gate — forward it, or send it back
//   RHM        validate it, then pass it up (or bounce it back)
//   PHN        receive, which is what makes records official
// There is no reject anywhere. 'approve' is gone too: it changed no stage, so
// it could never advance anything.
function actionsForRole(s, role) {
  const { from, at } = { from: s.status, at: s.current_stage }
  const atRhm = from === 'forwarded' && at === 'RHM'
  const atPhn = from === 'forwarded' && at === 'PHN'
  const out = []
  if (['draft', 'returned', 'rejected'].includes(from) && ['bhw', 'bhw-head', 'admin'].includes(role)) out.push('submit')
  if (['submitted', 'approved'].includes(from) && ['bhw-head', 'admin'].includes(role)) out.push('forward')
  if (from === 'submitted' && ['bhw-head', 'admin'].includes(role)) out.push('return')
  if (atRhm && ['rhm', 'rhm-head', 'admin'].includes(role)) out.push('forward', 'return')
  if (atPhn && ['phn', 'admin'].includes(role)) out.push('receive')
  return out
}
// Admin is the backstop: whatever any single desk could do applies.
const ACTIONS_FOR = (s, role) => (
  role === 'admin'
    ? [...new Set(['bhw', 'bhw-head', 'rhm', 'phn'].flatMap((r) => actionsForRole(s, r)))]
    : actionsForRole(s, role)
)

// Labels name the destination, since "forward" means a different desk
// depending on where the batch currently sits.
const ACTION_LABEL = (action, s, role) => {
  switch (action) {
    case 'forward': return role === 'bhw-head' ? 'Forward to RHM' : 'Forward to PHN'
    case 'return': return 'Return for Correction'
    case 'receive': return 'Receive as Official'
    case 'submit': return (s.status === 'returned' || s.status === 'rejected') ? 'Resubmit' : 'Submit'
    default: return action
  }
}
const ACTION_TONE = { submit: 'primary', forward: 'primary', receive: 'primary', return: 'outline' }

// Build a household -> member -> service tree. A submission almost always
// carries households, their members, and the services given to those members;
// rendering them as one flat list makes it impossible to tell whose record is
// whose, which is the whole point of a review screen.
function buildTree(records) {
  const houses = new Map()
  const house = (r) => {
    const key = r.household_id ?? `h:${r.household || 'unknown'}`
    if (!houses.has(key)) {
      houses.set(key, {
        key, id: r.household_id ?? null,
        label: r.household || 'Unlinked household',
        family: r.family, barangay: r.barangay, purok: r.purok,
        record: null, members: [], loose: [],
      })
    }
    return houses.get(key)
  }

  for (const r of records) {
    const h = house(r)
    if (r.record_type === 'household') { h.record = r; continue }
    const mk = r.member_id ?? `m:${r.member || r.record_type}`
    if (r.record_type === 'member') {
      h.members.push({ key: `member-${r.record_id}`, record: r, services: [] })
      continue
    }
    // A service row with no member row of its own still needs a home.
    let m = h.members.find((x) => x.key === mk)
    if (!m) {
      m = { key: mk, record: r.member ? { ...r, record_type: 'member', detail: {} } : null, services: [], ghost: !r.member }
      h.members.push(m)
    }
    m.services.push(r)
  }
  for (const h of houses.values()) h.members.sort((a, b) => (a.record?.member || '').localeCompare(b.record?.member || ''))
  return [...houses.values()]
}

// Per-type field labels shown inside a member row / service chip.
const SERVICE_FIELDS = {
  deworming: [['date_given', 'Date'], ['deworming_type', 'Type'], ['quantity', 'Qty']],
  vitamin_a: [['date_given', 'Date'], ['quantity', 'Qty']],
  family_planning: [['status', 'Status'], ['method_used', 'Method'], ['number_of_children', 'Children']],
}
const MEMBER_FIELDS = [['birth_date', 'Born'], ['sex', 'Sex'], ['relationship', 'Relationship'], ['civil_status', 'Civil']]

// One household accordion: summary line when collapsed, members when open.
function HouseholdBlock({ h, open, onToggle }) {
  const nMembers = h.members.length
  const nServices = h.members.reduce((n, m) => n + m.services.length, 0)
  return (
    <div className="mb-2 overflow-hidden rounded-lg border border-ld">
      <button
        type="button"
        onClick={onToggle}
        aria-expanded={open}
        className="flex w-full items-center justify-between gap-2 bg-slate-50 px-3 py-2 text-left hover:bg-lightprimary"
      >
        <span className="min-w-0">
          <span className="block truncate text-sm font-medium text-slate-800">{h.label}</span>
          <span className="block truncate text-xs text-bodytext">
            {h.family ? `${h.family} · ` : ''}{h.barangay || '—'}{h.purok ? ` · ${h.purok}` : ''}
            {' · '}{nMembers} member{nMembers === 1 ? '' : 's'}{nServices ? ` · ${nServices} service${nServices === 1 ? '' : 's'}` : ''}
          </span>
        </span>
        <span className="flex shrink-0 items-center gap-2">
          {h.record && <Badge tone="teal">HH</Badge>}
          {open ? <ChevronDown size={16} /> : <ChevronRight size={16} />}
        </span>
      </button>

      {open && (
        <div className="space-y-2 px-3 py-2">
          {h.record && (
            <div className="rounded-md bg-slate-50 p-2 text-xs">
              <p className="mb-1 font-semibold text-slate-700">Household details</p>
              <div className="flex flex-wrap gap-x-4 gap-y-1 text-slate-600">
                {(DETAIL_FIELDS.household || []).map(([k, label]) => (
                  <span key={k}><span className="text-bodytext">{label}:</span> {cellText(h.record.detail, k)}</span>
                ))}
              </div>
            </div>
          )}
          {h.members.length === 0 && <p className="text-xs text-bodytext">No members in this household.</p>}
          {h.members.map((m) => (
            <div key={m.key} className="rounded-md border border-ld p-2">
              <p className="text-xs font-semibold text-slate-800">
                {m.record?.member || `Record #${m.record?.record_id}`}
                {m.ghost && <span className="ml-1 font-normal text-bodytext">(service record only)</span>}
              </p>
              {m.record && MEMBER_FIELDS.some(([k]) => m.record.detail?.[k]) && (
                <div className="mt-1 flex flex-wrap gap-x-4 gap-y-0.5 text-xs text-slate-600">
                  {MEMBER_FIELDS.map(([k, label]) => (
                    m.record.detail?.[k] ? <span key={k}><span className="text-bodytext">{label}:</span> {String(m.record.detail[k])}</span> : null
                  ))}
                </div>
              )}
              {m.services.map((s) => (
                <div key={`${s.record_type}-${s.record_id}`} className="mt-1.5 flex flex-wrap items-center gap-1.5 border-t border-dashed border-ld pt-1.5 text-xs">
                  <Badge tone={typeTone(s.record_type)}>{REC_LABEL[s.record_type] || s.record_type}</Badge>
                  {(SERVICE_FIELDS[s.record_type] || []).map(([k, label]) => (
                    <span key={k} className="text-slate-600"><span className="text-bodytext">{label}:</span> {cellText(s.detail, k)}</span>
                  ))}
                </div>
              ))}
            </div>
          ))}
        </div>
      )}
    </div>
  )
}

const cellText = (d, key) => {
  const v = d?.[key]
  if (v === true) return 'Yes'
  if (v === false) return 'No'
  if (v === null || v === undefined || v === '') return '—'
  return String(v)
}

export function SubmissionsPage() {
  const qc = useQueryClient()
  const toast = useToast()
  const { user } = useAuth()
  const myRole = roleSlug(user)
  // Only the stages this role can actually see, so the filter never offers a
  // bucket that is guaranteed to be empty.
  const stageOptions = (STAGES_BY_ROLE[myRole] || []).map((k) => STAGE_OPTIONS[k])
  const createModal = useModal()
  const detailModal = useModal()
  const [stage, setStage] = useState('')
  const [subType, setSubType] = useState('')
  const [year, setYear] = useState(new Date().getFullYear())
  const yearOptions = [new Date().getFullYear() + 1, new Date().getFullYear(), new Date().getFullYear() - 1, new Date().getFullYear() - 2]
  const [detailId, setDetailId] = useState(null)
  const [openHouse, setOpenHouse] = useState(null)
  // Both "send back" outcomes need a written reason, so they share one
  // dialog. The other transitions carry no remarks and go straight through.
  const sendBackModal = useModal()
  const [sendBack, setSendBack] = useState(null) // { action, title, body, confirmLabel, chips }
  const [sendBackText, setSendBackText] = useState('')
  const [sendBackTouched, setSendBackTouched] = useState(false)
  const [form, setForm] = useState({ barangay_id: '', calendar_year: new Date().getFullYear(), submission_type: 'household', record_type: 'family', search: '', items: [] })

  const { data: barangays } = useQuery({ queryKey: ['barangays'], queryFn: async () => (await api.get('/barangays')).data.data })
  const { data, isLoading, isFetching, isError, refetch } = useQuery({
    queryKey: ['submissions', subType, stage, year],
    queryFn: async () => (await api.get('/submissions', {
      params: {
        submission_type: subType || undefined,
        stage: stage || undefined,
        calendar_year: year || undefined,
      },
    })).data,
  })
  const { data: detail } = useQuery({
    queryKey: ['submission', detailId],
    queryFn: async () => (await api.get(`/submissions/${detailId}`)).data.data,
    enabled: !!detailId,
  })
  const activeType = RECORD_TYPES.find((t) => t.value === form.record_type)
  const { data: candidates } = useQuery({
    queryKey: ['sub-candidates', form.record_type, form.search],
    queryFn: async () => (await api.get(activeType.endpoint, { params: { search: form.search || undefined, per_page: 8 } })).data.data || (await api.get(activeType.endpoint, { params: { search: form.search || undefined, per_page: 8 } })).data,
    enabled: createModal.open && form.search.length >= 2,
  })
  const candidateRows = Array.isArray(candidates) ? candidates : (candidates?.data || [])

  const tr = useMutation({
    mutationFn: async ({ id, action, remarks: rm }) => (await api.post(`/submissions/${id}/transition`, { action, remarks: rm || undefined })).data,
    onSuccess: (res, vars) => {
      qc.invalidateQueries({ queryKey: ['submissions'] }); qc.invalidateQueries({ queryKey: ['submission'] }); qc.invalidateQueries({ queryKey: ['notifications'] })
      const past = { submit: 'submitted', approve: 'approved', forward: 'forwarded', receive: 'received', return: 'returned', reject: 'rejected' }
      toast.success(`Submission ${past[vars.action] || vars.action}.`)
    },
    onError: (e) => toast.error(e.response?.data?.message || 'Transition failed.'),
  })
  const create = useMutation({
    mutationFn: async () => (await api.post('/submissions', {
      barangay_id: +form.barangay_id, calendar_year: +form.calendar_year,
      submission_type: form.submission_type, items: form.items,
    })).data,
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['submissions'] }); createModal.close(); setForm({ ...form, items: [], search: '' })
      toast.success('Submission created as draft.')
    },
    onError: (e) => toast.error(e.response?.data?.message || 'Failed to create submission.'),
  })

  const toggleItem = (rec) => {
    const exists = form.items.some((i) => i.record_type === form.record_type && i.record_id === rec.id)
    setForm({
      ...form,
      items: exists
        ? form.items.filter((i) => !(i.record_type === form.record_type && i.record_id === rec.id))
        : [...form.items, { record_type: form.record_type, record_id: rec.id, label: activeType.render(rec) }],
    })
  }

  const openDetail = (id) => { setDetailId(id); setOpenHouse(null); detailModal.openModal() }

  // Sending a batch back needs a written reason — it is the only thing the BHW
  // gets to go on — so it goes through its own dialog. Everything else
  // (submit, forward, receive) is a decision, not a message, and fires straight
  // through.
  const SEND_BACK = {
    return: {
      title: 'Return for Correction?',
      body: 'The submission goes back to the BHW, who corrects the records and resubmits it. Anything already PHN-received stays official and cannot be returned.',
      confirmLabel: 'Return to BHW',
      chips: ['Missing birth dates', 'Wrong purok / barangay', 'Duplicated members', 'Ineligible for service'],
    },
  }
  const askSendBack = (action) => { setSendBack({ action, ...SEND_BACK[action] }); sendBackModal.openModal() }
  const confirmSendBack = () => {
    if (!sendBackText.trim()) { toast.error('Give a reason so the BHW knows what to fix.'); return }
    tr.mutate({ id: detailId, action: sendBack.action, remarks: sendBackText.trim() }, {
      onSuccess: () => { sendBackModal.close(); setSendBackText('') },
    })
  }

  return (
    <div>
      <PageHeader
        title="Submissions" subtitle="BHW → BHW Head → RHM → PHN. Only PHN-received = official." icon={ClipboardList} crumbs="Home / Submissions"
      />
      <div className="mb-3 flex items-center justify-between gap-2">
        <span className="flex flex-wrap gap-2">
          <select className={inputCls} style={{ maxWidth: 140 }} value={year} onChange={(e) => setYear(e.target.value)} aria-label="Calendar year">
            <option value="">All years</option>
            {yearOptions.map((y) => <option key={y} value={y}>{y}</option>)}
          </select>
          <select className={inputCls} style={{ maxWidth: 190 }} value={subType} onChange={(e) => setSubType(e.target.value)} aria-label="Record type">
            <option value="">All record types</option>
            {SUBMISSION_TYPES.map((t) => <option key={t.value} value={t.value}>{t.label}</option>)}
          </select>
          <select className={inputCls} style={{ maxWidth: 200 }} value={stage} onChange={(e) => setStage(e.target.value)} aria-label="Workflow stage">
            <option value="">All stages</option>
            {stageOptions.map((s) => <option key={s.key} value={s.key}>{s.label}</option>)}
          </select>
        </span>
        {!isLoading && <Updating fetching={isFetching} />}
      </div>
      <DataTable loading={isLoading} error={isError} onRetry={() => refetch()} emptyTitle="No submissions yet" columns={[
        { key: 'id', label: 'ID' },
        {
          key: 'family_names', label: 'Family',
          render: (r) => (r.summary?.family_names?.length ? r.summary.family_names.join(', ') : '—'),
        },
        {
          key: 'household_numbers', label: 'Household No.',
          render: (r) => (r.summary?.household_numbers?.length ? r.summary.household_numbers.join(', ') : '—'),
        },
        {
          key: 'members', label: 'Members', align: 'right',
          render: (r) => <span className="tabular-nums">{r.summary?.members ?? 0}</span>,
        },
        {
          key: 'submission_type', label: 'Type',
          render: (r) => (
            <Badge tone={typeTone(r.submission_type)}>
              {r.submission_type === 'mixed' ? 'Household + members' : (SUBMISSION_TYPES.find((t) => t.value === r.submission_type)?.label || r.submission_type)}
            </Badge>
          ),
        },
        { key: 'status', label: 'Status', render: (r) => <Badge tone={toneFor(r.status)}>{r.status}</Badge> },
        { key: 'current_stage', label: 'Stage' }, { key: 'calendar_year', label: 'Year' },
        {
          key: 'open', label: '', render: (r) => (
            <button onClick={() => openDetail(r.id)} className="rounded border px-2 py-0.5 text-xs hover:border-primary hover:text-primary">Review</button>
          ),
        },
      ]} rows={data?.data || []} />

      {/* T4b/F3 — bhw-only empty-state pointer: the create button is gone for
          every role (T4) and bhw originates from the collection flows, so an
          empty queue must not read as a dead end for them. Other roles keep
          the plain empty state. */}
      {!isLoading && !isError && (data?.data || []).length === 0 && myRole === 'bhw' && (
        <p className="mt-2 text-xs text-bodytext">
          Nothing here yet? Submissions start from your collection flows — Households, Deworming, Vitamin A and Family Planning. Submit there and the batch appears in this queue.
        </p>
      )}

      {/* Create */}
      <Modal open={createModal.open} onClose={createModal.close} title="New submission"
        actions={<Button onClick={() => create.mutate()} disabled={create.isPending || !form.barangay_id || form.items.length === 0}>{create.isPending ? <><Spinner className="text-white" /> Saving…</> : `Submit (${form.items.length} records)`}</Button>}>
        <div className="space-y-3">
          <div className="grid grid-cols-3 gap-3">
            <Field label="Barangay">
              <select className={inputCls} value={form.barangay_id} onChange={(e) => setForm({ ...form, barangay_id: e.target.value })}>
                <option value="">Select…</option>
                {(barangays || []).map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
              </select>
            </Field>
            <Field label="Year"><input className={inputCls} type="number" value={form.calendar_year} onChange={(e) => setForm({ ...form, calendar_year: +e.target.value })} /></Field>
            <Field label="Type">
              <select className={inputCls} value={form.submission_type} onChange={(e) => setForm({ ...form, submission_type: e.target.value })}>
                <option value="household">household</option><option value="deworming">deworming</option>
                <option value="vitamin_a">vitamin_a</option><option value="family_planning">family_planning</option>
                <option value="mixed">mixed</option>
              </select>
            </Field>
          </div>
          <div className="flex gap-2">
            {RECORD_TYPES.map((t) => (
              <button key={t.value} onClick={() => setForm({ ...form, record_type: t.value, search: '' })}
                className={`rounded-md px-3 py-1.5 text-xs font-medium ${form.record_type === t.value ? 'bg-lightprimary text-primary' : 'border border-ld text-bodytext'}`}>
                {t.label}
              </button>
            ))}
          </div>
          <Field label={`Add ${activeType.label.toLowerCase()} (search, then tick)`}>
            <input className={inputCls} placeholder="Type at least 2 letters…" value={form.search} onChange={(e) => setForm({ ...form, search: e.target.value })} />
          </Field>
          {candidateRows.map((rec) => {
            const checked = form.items.some((i) => i.record_type === form.record_type && i.record_id === rec.id)
            return (
              <label key={rec.id} className="flex cursor-pointer items-center gap-2 rounded-lg border border-ld px-3 py-2 text-sm hover:border-primary">
                <input type="checkbox" checked={checked} onChange={() => toggleItem(rec)} className="accent-teal-700" />
                {activeType.render(rec)}
              </label>
            )
          })}
          {form.items.length > 0 && (
            <div className="rounded-lg bg-slate-50 p-3 text-xs">
              <p className="font-semibold">Staged records ({form.items.length})</p>
              <ul className="mt-1 list-disc pl-4">{form.items.map((i) => <li key={`${i.record_type}-${i.record_id}`}>{i.record_type}: {i.label}</li>)}</ul>
            </div>
          )}
        </div>
      </Modal>

      {/* Detail + audit timeline */}
      <Modal size="xl" open={detailModal.open} onClose={() => { detailModal.close(); setDetailId(null) }} title={`Submission #${detailId || ''}`}
        actions={
          <span className="flex flex-wrap gap-1.5">
            {(detail ? ACTIONS_FOR(detail, myRole) : []).map((a) => (
              <Button
                key={a} size="sm" variant={ACTION_TONE[a]} disabled={tr.isPending}
                onClick={() => (SEND_BACK[a] ? askSendBack(a) : tr.mutate({ id: detailId, action: a }))}
              >
                {ACTION_LABEL(a, detail, myRole)}
              </Button>
            ))}
            {detail && ACTIONS_FOR(detail, myRole).length === 0 && (
              <span className="text-xs text-bodytext">
                No action for you at the {detail.current_stage} stage.
              </span>
            )}
          </span>
        }>
        {!detail ? <p className="text-sm text-bodytext">Loading…</p> : (
          <div className="space-y-4">
            <p className="flex flex-wrap items-center gap-2 text-sm">
              <Badge tone={toneFor(detail.status)}>{detail.status}</Badge>
              <span className="text-bodytext">Stage: {detail.current_stage} · {detail.submission_type} · {detail.calendar_year}</span>
              {detail.submitter?.name && <span className="text-bodytext">· by {detail.submitter.name}</span>}
              {detail.status === 'received' && <Badge tone="green">Official for all</Badge>}
            </p>

            <StageProgress s={detail} />

            {tr.isPending && <p className="flex items-center gap-2 text-sm text-bodytext"><Spinner /> Applying transition…</p>}

            <div>
              <p className="mb-2 text-sm font-semibold">Records in this submission ({(detail.records || []).length})</p>
              {buildTree(detail.records || []).map((h) => (
                <HouseholdBlock
                  key={h.key}
                  h={h}
                  open={openHouse === h.key}
                  onToggle={() => setOpenHouse((cur) => (cur === h.key ? null : h.key))}
                />
              ))}
              {(detail.records || []).length === 0 && <p className="text-xs text-bodytext">No records attached.</p>}
            </div>
            <div>
              <p className="mb-2 flex items-center gap-1.5 text-sm font-semibold"><History size={15} /> Audit trail</p>
              <ol className="space-y-2 border-l-2 border-ld pl-4">
                {(detail.actions || []).map((a) => (
                  <li key={a.id} className="text-xs">
                    <p className="font-medium text-slate-800">{a.action} <span className="font-normal text-bodytext">· {a.from_status || '—'} → {a.to_status || '—'}</span></p>
                    <p className="text-bodytext">{a.user?.name} · {new Date(a.created_at).toLocaleString()}</p>
                    {a.remarks && <p className="mt-0.5 rounded bg-slate-50 p-1.5 text-slate-700">“{a.remarks}”</p>}
                  </li>
                ))}
                {(detail.actions || []).length === 0 && <li className="text-xs text-bodytext">No actions yet.</li>}
              </ol>
            </div>
          </div>
        )}
      </Modal>

      {/* Return / reject confirmation — a written reason is required. */}
      <Modal
        open={sendBackModal.open}
        onClose={() => { sendBackModal.close(); setSendBackText(''); setSendBackTouched(false) }}
        title={sendBack?.title || ''}
        actions={
          <>
            <Button variant="outline" onClick={() => { sendBackModal.close(); setSendBackText('') }} disabled={tr.isPending}>Cancel</Button>
            <Button variant={sendBack?.action === 'reject' ? 'danger' : 'primary'} onClick={confirmSendBack} disabled={tr.isPending || !sendBackText.trim()}>              {tr.isPending ? <><Spinner className="text-white" /> Working…</> : sendBack?.confirmLabel}
            </Button>
          </>
        }
      >
        <div className="space-y-3">
          <p className="text-sm text-slate-700">{sendBack?.body}</p>
          <Field label="Reason (required)" error={sendBackTouched && !sendBackText.trim() ? 'A reason is required.' : undefined}>
            <textarea
              className={`${inputCls} min-h-24`}
              placeholder="e.g. members are missing birth dates, so eligibility can't be checked…"
              value={sendBackText}
              onChange={(e) => { setSendBackText(e.target.value); setSendBackTouched(true) }}
              onBlur={() => setSendBackTouched(true)}
            />
          </Field>
          <div className="flex flex-wrap gap-1.5">
            {(sendBack?.chips || []).map((t) => (
              <button key={t} type="button" onClick={() => { setSendBackText(t); setSendBackTouched(true) }}
                className="rounded-full border border-ld px-2.5 py-1 text-xs text-slate-600 hover:border-error hover:text-error">
                {t}
              </button>
            ))}
          </div>
        </div>
      </Modal>
    </div>
  )
}

