import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { ClipboardList, History, CheckCircle2, CircleDot, RotateCcw, ChevronDown, ChevronRight, Trash2, Send } from 'lucide-react'
import api from '../../services/api'
import { PageHeader, Badge, Button, Spinner, Updating } from '../../components/ui/ui'
import { MultiSelect } from '../../components/ui/MultiSelect'
import { DataTable } from '../../components/tables/DataTable'
import { Modal, Field } from '../../components/modals/Modal'
import { useModal } from '../../components/modals/useModal'
import { inputCls } from '../../lib/form'
import { SANITATION_FIELDS, sanitationSlugSet } from '../../lib/sanitation'
import { useToast } from '../../components/ui/Toaster'
import { useAuth } from '../../services/auth'
import { roleSlug } from '../../lib/role'

const toneFor = (s) => ({ draft: 'slate', submitted: 'amber', returned: 'red', approved: 'teal', forwarded: 'amber', received: 'green', rejected: 'red' }[s] || 'slate')
// Only household and family planning are field-submittable. WRA, Deworming
// and Vitamin A are PHN-supplied records and never appear as a submission type.
const SUBMISSION_TYPES = [
  { value: 'household', label: 'Households' },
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
  Rejected: { key: 'Rejected', label: 'Rejected' },
}
const STAGES_BY_ROLE = {
  admin: ['BHW Head', 'RHM', 'PHN', 'Rejected'],
  // The BHW Head's list covers exactly these three: everything they manage
  // that the PHN has not yet received.
  'bhw-head': ['BHW Head', 'RHM', 'PHN'],
  bhw: ['BHW Head', 'RHM', 'PHN', 'Rejected'],
  rhm: ['RHM', 'PHN'],
  'rhm-head': ['RHM', 'PHN'],
  // The PHN queue is work awaiting receipt — received batches become official
  // and leave this queue.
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
  { value: 'household', label: 'Households', endpoint: '/households', render: (r) => `${r.household_name} (${r.household_no}) · ${r.purok}` },
  { value: 'family', label: 'Families', endpoint: '/families', render: (r) => `${r.family_name}${r.household ? ` · ${r.household.household_no || r.household.household_name}` : ''}` },
  { value: 'member', label: 'Family Members', endpoint: '/members', render: (r) => `${r.first_name} ${r.last_name} · ${r.birth_date}` },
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
  household: [['household_name', 'Household'], ['household_no', 'Household No.'], ['family_count', 'Families'], ['member_count', 'Family Members']],
  member: [['last_name', 'Last'], ['first_name', 'First'], ['birth_date', 'Birth'], ['sex', 'Sex'], ['relationship', 'Relationship'], ['civil_status', 'Civil Status'], ['philhealth_id', 'PhilHealth']],
  deworming: [['date_given', 'Date Given'], ['deworming_type', 'Type'], ['quantity', 'Quantity'], ['remarks', 'Remarks']],
  vitamin_a: [['date_given', 'Date Given'], ['quantity', 'Quantity'], ['remarks', 'Remarks']],
  family_planning: [['status', 'Status'], ['is_pregnant', 'Pregnant'], ['method_used', 'Method'], ['education', 'Education'], ['occupation', 'Occupation'], ['number_of_children', 'Children'], ['monthly_income', 'Monthly Income']],
}
const REC_LABEL = { family: 'Household', household: 'Family', member: 'Family Member', deworming: 'Deworming', vitamin_a: 'Vitamin A', family_planning: 'Family Planning' }

// Mirrors the server matrix in SubmissionController@transition. The server is
// still the authority — this only keeps the modal from offering buttons that
// are guaranteed to 403.
// Each desk has one job:
//   BHW        submit / resubmit their own batch
//   BHW Head   the correction gate — forward it, or send it back
//   RHM        validate it, then pass it up
//   PHN        receive, which is what makes records official
// There is no reject anywhere. 'approve' is gone too: it changed no stage, so
// it could never advance anything.
function actionsForRole(s, role) {
  const { from, at } = { from: s.status, at: s.current_stage }
  const atRhm = from === 'forwarded' && at === 'RHM'
  const atPhn = from === 'forwarded' && at === 'PHN'
  const out = []
  // A returned batch is corrected in the collection flow, which resubmits the
  // existing submission automatically — so the review screen deliberately has
  // no manual Resubmit button for it. Submission itself belongs to the BHW.
  if (['draft', 'rejected'].includes(from) && role === 'bhw') out.push('submit')
  if (['submitted', 'approved'].includes(from) && ['bhw-head', 'admin'].includes(role)) out.push('forward')
  if (from === 'submitted' && ['bhw-head', 'admin'].includes(role)) out.push('return')
  if (atRhm && ['rhm', 'rhm-head', 'admin'].includes(role)) out.push('forward')
  if (atPhn && ['phn', 'admin'].includes(role)) out.push('receive')
  return out
}
// Admin is the backstop: whatever any single desk could do applies.
const ACTIONS_FOR = (s, role) => (
  role === 'admin'
    ? [...new Set(['bhw', 'bhw-head', 'rhm', 'phn'].flatMap((r) => actionsForRole(s, r)))]
    : actionsForRole(s, role)
)
const canDeleteSubmission = (s, role) => role === 'bhw' && (
  ['draft', 'returned', 'rejected'].includes(s.status)
  || (s.status === 'submitted' && s.current_stage === 'BHW Head')
)
const DELETE_LABEL = (s) => (s.status === 'submitted' ? 'Cancel submission' : 'Delete submission')
const DELETE_COPY = (s) => (s.status === 'submitted'
  ? {
      title: 'Cancel this submission?',
      body: 'It will be withdrawn before the BHW Head reviews it. The health records stay in Data Collection and can be submitted again later.',
      confirm: 'Cancel submission',
    }
  : {
      title: 'Delete this submission?',
      body: 'It will be removed along with its review history. The health records stay in Data Collection and can be submitted again later.',
      confirm: 'Delete submission',
    })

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
        label: r.household_name || r.household || 'Unlinked family',
        family: r.family, familyId: r.family_id ?? null,
        familyHouseholdNo: r.family_household_no || '',
        barangay: r.barangay, purok: r.purok,
        sanitation: r.sanitation || [],
        record: null, members: [], loose: [],
      })
    }
    return houses.get(key)
  }

  for (const r of records) {
    const h = house(r)
    if (!h.sanitation?.length && r.sanitation?.length) h.sanitation = r.sanitation
    if (h.familyId == null && r.family_id != null) h.familyId = r.family_id
    if (!h.family && r.family) h.family = r.family
    if (!h.familyHouseholdNo && r.family_household_no) h.familyHouseholdNo = r.family_household_no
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

// A batch can carry several families from one household, or records from
// several households. Sanitation belongs to the household (backend family),
// so group the family blocks and render it once per household.
function buildHouseholdGroups(records) {
  const groups = new Map()
  for (const h of buildTree(records)) {
    const key = h.familyId != null
      ? `f:${h.familyId}`
      : `u:${h.family || ''}|${h.barangay || ''}|${h.purok || ''}`
    if (!groups.has(key)) {
      groups.set(key, {
        key, familyId: h.familyId, label: h.family || 'Unlinked household',
        householdNo: h.familyHouseholdNo || '',
        barangay: h.barangay, purok: h.purok,
        sanitation: h.sanitation || [], families: [],
      })
    }
    const g = groups.get(key)
    if (!g.sanitation?.length && h.sanitation?.length) g.sanitation = h.sanitation
    if (!g.householdNo && h.familyHouseholdNo) g.householdNo = h.familyHouseholdNo
    if (!g.barangay && h.barangay) g.barangay = h.barangay
    if (!g.purok && h.purok) g.purok = h.purok
    if (g.label === 'Unlinked household' && h.family) g.label = h.family
    g.families.push(h)
  }
  return [...groups.values()]
}

// Per-type field labels shown inside a member row / service chip.
const SERVICE_FIELDS = {
  deworming: [['date_given', 'Date'], ['deworming_type', 'Type'], ['quantity', 'Qty']],
  vitamin_a: [['date_given', 'Date'], ['quantity', 'Qty']],
  // Family planning shows the full survey in the review modal.
  family_planning: [
    ['status', 'Status'], ['is_pregnant', 'Pregnant'], ['method_used', 'Method'],
    ['education', 'Education'], ['occupation', 'Occupation'],
    ['number_of_children', 'Children'], ['monthly_income', 'Monthly Income'],
  ],
}
const MEMBER_FIELDS = [['birth_date', 'Born'], ['sex', 'Sex'], ['relationship', 'Relationship'], ['civil_status', 'Civil']]

function HouseholdGroup({ group, openHouse, setOpenHouse }) {
  const sanitation = sanitationSlugSet(group.sanitation)
  const nFamilies = group.families.length
  return (
    <div className="mb-3 rounded-xl border border-ld">
      <div className="border-b border-ld bg-slate-50 px-3 py-2">
        <p className="text-sm font-medium text-slate-800">Household: {group.label}</p>
        <p className="text-xs text-bodytext">
          Household No.: <b className="text-slate-800">{group.householdNo || '—'}</b>
          {' · '}{group.barangay || '—'}{group.purok ? ` · ${group.purok}` : ''}
          {' · '}{nFamilies} famil{nFamilies === 1 ? 'y' : 'ies'}
        </p>
        <div className="mt-1.5 rounded-md bg-white p-2 text-xs">
          <p className="mb-1 font-semibold text-slate-700">Household sanitation</p>
          <div className="flex flex-wrap gap-x-4 gap-y-1 text-slate-600">
            {SANITATION_FIELDS.map(({ slug, label }) => (
              <span key={slug}><span className="text-bodytext">{label}:</span> {sanitation.has(slug) ? 'With' : 'Without'}</span>
            ))}
          </div>
        </div>
      </div>
      <div className="p-2">
        {group.families.map((h) => (
          <HouseholdBlock
            key={h.key}
            h={h}
            open={openHouse === h.key}
            onToggle={() => setOpenHouse((cur) => (cur === h.key ? null : h.key))}
          />
        ))}
      </div>
    </div>
  )
}

// One family accordion: summary line when collapsed, members when open.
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
          <span className="block truncate text-sm font-medium text-slate-800">Family: {h.label}</span>
          <span className="block truncate text-xs text-bodytext">
            {nMembers} family member{nMembers === 1 ? '' : 's'}{nServices ? ` · ${nServices} service${nServices === 1 ? '' : 's'}` : ''}
          </span>
        </span>
        <span className="flex shrink-0 items-center gap-2">
          {h.record && <Badge tone="teal">Family</Badge>}
          {open ? <ChevronDown size={16} /> : <ChevronRight size={16} />}
        </span>
      </button>

      {open && (
        <div className="space-y-2 px-3 py-2">
          {h.record && (
            <div className="rounded-md bg-slate-50 p-2 text-xs">
              <p className="mb-1 font-semibold text-slate-700">Family details</p>
              <div className="flex flex-wrap gap-x-4 gap-y-1 text-slate-600">
                {(DETAIL_FIELDS.household || []).map(([k, label]) => (
                  <span key={k}><span className="text-bodytext">{label}:</span> {cellText(h.record.detail, k)}</span>
                ))}
              </div>
            </div>
          )}
          {h.members.length === 0 && <p className="text-xs text-bodytext">No family members in this family.</p>}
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
              {m.services.map((s) => {
                const fields = SERVICE_FIELDS[s.record_type] || []
                if (s.record_type === 'family_planning') {
                  return (
                    <div key={`${s.record_type}-${s.record_id}`} className="mt-2 rounded-md border border-ld bg-white p-2 text-xs">
                      <div className="mb-1.5 flex items-center gap-1.5">
                        <Badge tone={typeTone(s.record_type)}>{REC_LABEL[s.record_type] || s.record_type}</Badge>
                      </div>
                      <dl className="grid grid-cols-2 gap-1.5 sm:grid-cols-3">
                        {fields.map(([k, label]) => (
                          <div key={k} className="rounded-md bg-slate-50 px-2 py-1">
                            <dt className="text-[10px] uppercase tracking-wide text-bodytext">{label}</dt>
                            <dd className="font-medium text-slate-700">{cellText(s.detail, k)}</dd>
                          </div>
                        ))}
                      </dl>
                    </div>
                  )
                }
                return (
                  <div key={`${s.record_type}-${s.record_id}`} className="mt-1.5 flex flex-wrap items-center gap-1.5 border-t border-dashed border-ld pt-1.5 text-xs">
                    <Badge tone={typeTone(s.record_type)}>{REC_LABEL[s.record_type] || s.record_type}</Badge>
                    {fields.map(([k, label]) => (
                      <span key={k} className="text-slate-600"><span className="text-bodytext">{label}:</span> {cellText(s.detail, k)}</span>
                    ))}
                  </div>
                )
              })}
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
  // RHM and PHN review across several barangays, so they get a multi-select
  // that narrows their queue without changing its scope.
  const canFilterBarangays = ['rhm', 'rhm-head', 'phn'].includes(myRole)
  const createModal = useModal()
  const detailModal = useModal()
  const [barangayIds, setBarangayIds] = useState([])
  const [stage, setStage] = useState('')
  const [tab, setTab] = useState('household')
  const [year, setYear] = useState(new Date().getFullYear())
  const yearOptions = [new Date().getFullYear() + 1, new Date().getFullYear(), new Date().getFullYear() - 1, new Date().getFullYear() - 2]
  const [detailId, setDetailId] = useState(null)
  const [openHouse, setOpenHouse] = useState(null)
  // Multi-select forwarding: a desk with several batches waiting can move them
  // on in one go instead of opening each one.
  const [selected, setSelected] = useState(() => new Set())
  const forwardModal = useModal()
  const receiveModal = useModal()
  // Both "send back" outcomes need a written reason, so they share one
  // dialog. The other transitions carry no remarks and go straight through.
  const sendBackModal = useModal()
  const [sendBack, setSendBack] = useState(null) // { action, title, body, confirmLabel, chips }
  const [sendBackText, setSendBackText] = useState('')
  const [sendBackTouched, setSendBackTouched] = useState(false)
  const deleteModal = useModal()
  const [form, setForm] = useState({ barangay_id: '', calendar_year: new Date().getFullYear(), submission_type: 'household', record_type: 'family', search: '', items: [] })

  const { data: barangays } = useQuery({ queryKey: ['barangays'], queryFn: async () => (await api.get('/barangays')).data.data })
  const { data, isLoading, isFetching, isError, refetch } = useQuery({
    queryKey: ['submissions', tab, stage, year, barangayIds.join(',')],
    queryFn: async () => (await api.get('/submissions', {
      params: {
        submission_type: tab,
        stage: stage || undefined,
        calendar_year: year || undefined,
        barangay_ids: barangayIds.length ? barangayIds : undefined,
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
  const del = useMutation({
    mutationFn: async (id) => (await api.delete(`/submissions/${id}`)).data,
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['submissions'] })
      qc.invalidateQueries({ queryKey: ['submission'] })
      qc.invalidateQueries({ queryKey: ['notifications'] })
      qc.invalidateQueries({ queryKey: ['households-ready'] })
      qc.invalidateQueries({ queryKey: ['service-ready'] })
      qc.invalidateQueries({ queryKey: ['dashboard'] })
      deleteModal.close()
      detailModal.close()
      setDetailId(null)
      toast.success('Submission removed. The records can be submitted again.')
    },
    onError: (e) => toast.error(e.response?.data?.message || 'Could not delete submission.'),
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
      chips: ['Missing birth dates', 'Wrong purok / barangay', 'Duplicated family members', 'Ineligible for service'],
    },
  }
  const askSendBack = (action) => { setSendBack({ action, ...SEND_BACK[action] }); sendBackModal.openModal() }
  const confirmSendBack = () => {
    if (!sendBackText.trim()) { toast.error('Give a reason so the BHW knows what to fix.'); return }
    tr.mutate({ id: detailId, action: sendBack.action, remarks: sendBackText.trim() }, {
      onSuccess: () => { sendBackModal.close(); setSendBackText('') },
    })
  }
  const deleteCopy = detail ? DELETE_COPY(detail) : null

  // Selection covers rows this role can forward or receive right now; a stale
  // or filtered-out id is ignored.
  const rows = data?.data || []
  const fpRows = (r) => r.summary?.family_planning || []
  const fpFirst = (r) => fpRows(r)[0] || null
  const canForward = (r) => ACTIONS_FOR(r, myRole).includes('forward')
  const canReceive = (r) => ACTIONS_FOR(r, myRole).includes('receive')
  const canBulk = (r) => canForward(r) || canReceive(r)
  const selectableRows = rows.filter(canBulk)
  const forwardableRows = rows.filter(canForward)
  const receivableRows = rows.filter(canReceive)
  const selectedForward = rows.filter((r) => selected.has(r.id) && canForward(r))
  const selectedReceive = rows.filter((r) => selected.has(r.id) && canReceive(r))
  const allSelected = selectableRows.length > 0 && selectableRows.every((r) => selected.has(r.id))
  const toggleSelected = (id) => setSelected((prev) => {
    const next = new Set(prev)
    if (next.has(id)) next.delete(id)
    else next.add(id)
    return next
  })
  const toggleAll = () => setSelected(allSelected ? new Set() : new Set(selectableRows.map((r) => r.id)))
  const bulkForward = useMutation({
    mutationFn: async (ids) => {
      let ok = 0, failed = 0
      let firstError = ''
      for (const id of ids) {
        try {
          await api.post(`/submissions/${id}/transition`, { action: 'forward' })
          ok++
        } catch (e) {
          failed++
          if (!firstError) firstError = e.response?.data?.message || e.message || ''
        }
      }
      return { ok, failed, firstError }
    },
    onSuccess: ({ ok, failed, firstError }) => {
      qc.invalidateQueries({ queryKey: ['submissions'] })
      qc.invalidateQueries({ queryKey: ['submission'] })
      qc.invalidateQueries({ queryKey: ['notifications'] })
      qc.invalidateQueries({ queryKey: ['dashboard'] })
      setSelected(new Set())
      forwardModal.close()
      if (failed > 0) toast.error(`${ok} forwarded, ${failed} failed.${firstError ? ` ${firstError}` : ''}`, 8000)
      else toast.success(`${ok} submission${ok === 1 ? '' : 's'} forwarded.`)
    },
    onError: (e) => toast.error(e.response?.data?.message || 'Could not forward the selected submissions.'),
  })
  const bulkReceive = useMutation({
    mutationFn: async (ids) => {
      let ok = 0, failed = 0
      let firstError = ''
      for (const id of ids) {
        try {
          await api.post(`/submissions/${id}/transition`, { action: 'receive' })
          ok++
        } catch (e) {
          failed++
          if (!firstError) firstError = e.response?.data?.message || e.message || ''
        }
      }
      return { ok, failed, firstError }
    },
    onSuccess: ({ ok, failed, firstError }) => {
      qc.invalidateQueries({ queryKey: ['submissions'] })
      qc.invalidateQueries({ queryKey: ['submission'] })
      qc.invalidateQueries({ queryKey: ['notifications'] })
      qc.invalidateQueries({ queryKey: ['dashboard'] })
      qc.invalidateQueries({ queryKey: ['households-official'] })
      qc.invalidateQueries({ queryKey: ['service-official'] })
      setSelected(new Set())
      receiveModal.close()
      if (failed > 0) toast.error(`${ok} received, ${failed} failed.${firstError ? ` ${firstError}` : ''}`, 8000)
      else toast.success(`${ok} submission${ok === 1 ? '' : 's'} received — records are now official.`)
    },
    onError: (e) => toast.error(e.response?.data?.message || 'Could not receive the selected submissions.'),
  })

  return (
    <div>
      <PageHeader
        title="Submissions" subtitle="BHW → BHW Head → RHM → PHN. Only PHN-received = official." icon={ClipboardList} crumbs="Home / Submissions"
      />
      <div className="mb-4 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
        <div className="flex shrink-0 gap-1.5">
          {[
            { key: 'household', label: 'Households' },
            { key: 'family_planning', label: 'Family Planning' },
          ].map((t) => (
            <button
              key={t.key}
              onClick={() => { setTab(t.key); setSelected(new Set()) }}
              className={`rounded-lg px-4 py-2 text-sm font-medium ${tab === t.key ? 'bg-primary text-white' : 'border border-ld bg-white text-bodytext hover:text-primary'}`}
            >
              {t.label}
            </button>
          ))}
        </div>
        <div className="flex flex-wrap items-center gap-2 sm:justify-end">
          <div className="grid w-full grid-cols-2 gap-2 sm:flex sm:w-auto">
            {canFilterBarangays && (
              <MultiSelect
                options={(barangays || []).map((b) => ({ id: b.id, label: b.name }))}
                value={barangayIds}
                onChange={setBarangayIds}
                allLabel="All barangays"
                ariaLabel="Filter by barangay"
                maxWidth={200}
                searchable
              />
            )}
            <select className={`${inputCls} sm:max-w-[140px]`} value={year} onChange={(e) => setYear(e.target.value)} aria-label="Calendar year">
              <option value="">All years</option>
              {yearOptions.map((y) => <option key={y} value={y}>{y}</option>)}
            </select>
            <select className={`${inputCls} sm:max-w-[200px]`} value={stage} onChange={(e) => setStage(e.target.value)} aria-label="Workflow stage">
              <option value="">All stages</option>
              {stageOptions.map((s) => <option key={s.key} value={s.key}>{s.label}</option>)}
            </select>
          </div>
          {forwardableRows.length > 0 && (
            <Button
              size="sm" variant="outline"
              disabled={bulkForward.isPending || selectedForward.length === 0}
              onClick={forwardModal.openModal}
              title={selectedForward.length ? 'Forward the selected submissions' : 'Select submissions to forward'}
            >
              <Send size={14} /> Forward selected{selectedForward.length ? ` (${selectedForward.length})` : ''}
            </Button>
          )}
          {receivableRows.length > 0 && (
            <Button
              size="sm"
              disabled={bulkReceive.isPending || selectedReceive.length === 0}
              onClick={receiveModal.openModal}
              title={selectedReceive.length ? 'Receive the selected submissions as official' : 'Select submissions to receive'}
            >
              <CheckCircle2 size={14} /> Receive selected{selectedReceive.length ? ` (${selectedReceive.length})` : ''}
            </Button>
          )}
          {!isLoading && <Updating fetching={isFetching} />}
        </div>
      </div>
      <DataTable
        loading={isLoading} error={isError} onRetry={() => refetch()}
        emptyTitle={tab === 'household' ? 'No household submissions yet' : 'No family planning submissions yet'}
        columns={[
          ...(selectableRows.length > 0 ? [{
            key: 'select',
            label: (
              <input
                type="checkbox" checked={allSelected} onChange={toggleAll}
                aria-label="Select all actionable submissions"
                className="h-4 w-4 accent-teal-700"
              />
            ),
            render: (r) => (
              <input
                type="checkbox" checked={selected.has(r.id)} disabled={!canBulk(r)}
                onChange={() => toggleSelected(r.id)}
                aria-label={`Select submission ${r.id}`}
                className="h-4 w-4 accent-teal-700 disabled:opacity-30"
              />
            ),
          }] : []),
          { key: 'id', label: 'ID' },
          ...(tab === 'household' ? [
            {
              key: 'household_names', label: 'Household',
              render: (r) => (r.summary?.household_names?.length ? r.summary.household_names.join(', ') : '—'),
            },
            {
              key: 'household_numbers', label: 'Household No.',
              render: (r) => (r.summary?.household_numbers?.length ? r.summary.household_numbers.join(', ') : '—'),
            },
            {
              key: 'members', label: 'Family Members', align: 'right',
              render: (r) => <span className="tabular-nums">{r.summary?.members ?? 0}</span>,
            },
            {
              key: 'submission_type', label: 'Type',
              render: (r) => (
                <Badge tone={typeTone(r.submission_type)}>
                  {r.submission_type === 'mixed' ? 'Family + Family Members' : (SUBMISSION_TYPES.find((t) => t.value === r.submission_type)?.label || r.submission_type)}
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
          ] : [
            {
              key: 'member', label: 'Family Member',
              render: (r) => {
                const fp = fpRows(r)
                return fp.length ? fp.map((x) => x.member || `#${x.id}`).join(', ') : '—'
              },
            },
            {
              key: 'fp_status', label: 'Status',
              render: (r) => {
                const fp = fpFirst(r)
                return fp ? <Badge tone={fp.status === 'User' ? 'green' : 'slate'}>{fp.status}</Badge> : '—'
              },
            },
            {
              key: 'pregnant', label: 'Pregnant',
              render: (r) => {
                const fp = fpFirst(r)
                return fp ? (fp.is_pregnant ? 'Yes' : 'No') : '—'
              },
            },
            { key: 'method', label: 'Method', render: (r) => fpFirst(r)?.method_used || '—' },
            { key: 'fp_year', label: 'Year', render: (r) => fpFirst(r)?.calendar_year || r.calendar_year },
            { key: 'status', label: 'Submission', render: (r) => <Badge tone={toneFor(r.status)}>{r.status}</Badge> },
            { key: 'current_stage', label: 'Stage' },
            {
              key: 'open', label: '', render: (r) => (
                <button onClick={() => openDetail(r.id)} className="rounded border px-2 py-0.5 text-xs hover:border-primary hover:text-primary">Review</button>
              ),
            },
          ]),
        ]}
        rows={rows}
      />

      {/* T4b/F3 — bhw-only empty-state pointer: the create button is gone for
          every role (T4) and bhw originates from the collection flows, so an
          empty queue must not read as a dead end for them. Other roles keep
          the plain empty state. */}
      {!isLoading && !isError && rows.length === 0 && myRole === 'bhw' && (
        <p className="mt-2 text-xs text-bodytext">
          Nothing here yet? Submissions start from your collection flows — Households, Families, Deworming, Vitamin A and Family Planning. Submit there and the batch appears in this queue.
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
                <option value="household">household</option>
                <option value="family_planning">family planning</option>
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
            {detail && canDeleteSubmission(detail, myRole) && (
              <Button size="sm" variant="danger" disabled={tr.isPending || del.isPending} onClick={deleteModal.openModal}>
                <Trash2 size={14} /> {DELETE_LABEL(detail)}
              </Button>
            )}
            {detail && ACTIONS_FOR(detail, myRole).length === 0 && !canDeleteSubmission(detail, myRole) && (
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
              {buildHouseholdGroups(detail.records || []).map((g) => (
                <HouseholdGroup
                  key={g.key}
                  group={g}
                  openHouse={openHouse}
                  setOpenHouse={setOpenHouse}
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
              placeholder="e.g. family members are missing birth dates, so eligibility can't be checked…"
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

      <Modal
        open={deleteModal.open}
        onClose={deleteModal.close}
        title={deleteCopy?.title || 'Delete submission?'}
        actions={
          <>
            <Button variant="outline" onClick={deleteModal.close} disabled={del.isPending}>Keep</Button>
            <Button variant="danger" onClick={() => del.mutate(detailId)} disabled={del.isPending || !detailId}>
              {del.isPending ? <><Spinner className="text-white" /> Working…</> : (deleteCopy?.confirm || 'Delete submission')}
            </Button>
          </>
        }
      >
        <p className="text-sm text-slate-700">{deleteCopy?.body}</p>
      </Modal>

      <Modal
        open={forwardModal.open}
        onClose={() => !bulkForward.isPending && forwardModal.close()}
        title={`Forward ${selectedForward.length} submission${selectedForward.length === 1 ? '' : 's'}?`}
        actions={
          <>
            <Button variant="outline" onClick={forwardModal.close} disabled={bulkForward.isPending}>Cancel</Button>
            <Button
              onClick={() => bulkForward.mutate(selectedForward.map((r) => r.id))}
              disabled={bulkForward.isPending || selectedForward.length === 0}
            >
              {bulkForward.isPending
                ? <><Spinner className="text-white" /> Forwarding…</>
                : <><Send size={14} /> Forward {selectedForward.length}</>}
            </Button>
          </>
        }
      >
        <p className="text-sm text-slate-700">
          The selected submissions move to the next desk. Only batches this desk can forward right now are included.
        </p>
      </Modal>

      <Modal
        open={receiveModal.open}
        onClose={() => !bulkReceive.isPending && receiveModal.close()}
        title={`Receive ${selectedReceive.length} submission${selectedReceive.length === 1 ? '' : 's'} as official?`}
        actions={
          <>
            <Button variant="outline" onClick={receiveModal.close} disabled={bulkReceive.isPending}>Cancel</Button>
            <Button
              onClick={() => bulkReceive.mutate(selectedReceive.map((r) => r.id))}
              disabled={bulkReceive.isPending || selectedReceive.length === 0}
            >
              {bulkReceive.isPending
                ? <><Spinner className="text-white" /> Receiving…</>
                : <><CheckCircle2 size={14} /> Receive {selectedReceive.length}</>}
            </Button>
          </>
        }
      >
        <p className="text-sm text-slate-700">
          Receiving makes the selected submissions' records official and locks them. This cannot be undone.
        </p>
      </Modal>
    </div>
  )
}

