import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { useEffect, useMemo, useState } from 'react'
import {
  Download, RefreshCw, Plus, Pencil, ChevronDown, ChevronRight,
  Trash2, ClipboardList, Search, Users,
} from 'lucide-react'
import api from '../../services/api'
import { useAuth } from '../../services/auth'
import { roleSlug } from '../../lib/role'
import { PageHeader, Button, Card, Badge, Spinner } from '../../components/ui/ui'
import { Modal, Field } from '../../components/modals/Modal'
import { useModal } from '../../components/modals/useModal'
import { RelationshipField } from '../../components/forms/RelationshipField'
import { inputCls } from '../../lib/form'
import { formatDate, formatAge } from '../../lib/format'
import { eligibleFamilyPlanning } from '../../lib/eligibility'
import { SANITATION_FIELDS } from '../../lib/sanitation'
import { useToast } from '../../components/ui/Toaster'
import { SyncOverlay } from '../../components/status/SyncOverlay'
import { cachedAssignment } from '../../lib/assignment'
import { downloadOfflineCopy, downloadHouseholdCopy } from '../../lib/preload'
import { db, queueOp, queueUpdate, allRows, getMeta, clearDeviceData, SYNC } from '../../services/db'
import { syncOne, syncOutbox, retryItem, discardItem } from '../../services/sync'

// Write server results (or intended offline changes) straight into the
// on-device copy so the page reflects them instantly — no waiting for the
// next download. Synced rows are keyed by serverId.
async function mirrorRow(table, serverId, patch) {
  const clean = Object.fromEntries(Object.entries(patch).filter(([, v]) => v !== undefined))
  const existing = await db[table].where('serverId').equals(serverId).first()
  if (existing) await db[table].update(existing.id, { ...clean, updatedAt: new Date().toISOString() })
  else await db[table].add({ serverId, ...clean, updatedAt: new Date().toISOString() })
  return existing
}

// Patch a not-yet-synced queued create in place (edits before first sync).
// Returns false when the row is gone (already synced/discarded).
async function patchQueuedCreate(outboxId, patch) {
  const row = await db.outbox.get(outboxId)
  if (!row || row.synced !== SYNC.PENDING || row.op !== 'create') return false
  const clean = Object.fromEntries(Object.entries(patch).filter(([, v]) => v !== undefined))
  await db.outbox.update(outboxId, { payload: { ...row.payload, ...clean } })
  return true
}

const EMPTY_MEMBER = { first_name: '', middle_name: '', last_name: '', birth_date: '', sex: 'Female', relationship: '', civil_status: 'Single', philhealth_id: '' }
const SURVEY_TYPES = [
  { value: 'family_planning', label: 'Family Planning', icon: ClipboardList },
]
const OUTBOX_ENTITY = { family_planning: 'familyPlanning' }

// Eligibility (§8). Members outside the range cannot be recorded — the server
// enforces the same rule, this explains it upfront.
function eligibility(mem) {
  if (!mem?.birthDate) return { ok: false, reason: 'Birth date is required to check eligibility.' }
  const ok = eligibleFamilyPlanning(mem.birthDate, mem.sex)
  return { ok, reason: ok ? '' : 'Family planning covers women aged 10 to 49.' }
}

function EligBadges({ mem, counts, onPick }) {
  const specs = [
    ['FP', 'family_planning', eligibleFamilyPlanning(mem.birthDate, mem.sex)],
  ]
  return (
    <span className="ml-1 inline-flex gap-1" title="Tap to view existing records">
      {specs.map(([label, t, ok]) => {
        const n = counts?.[t] || 0
        return (
          <button
            key={label}
            onClick={() => onPick(t)}
            title={`${label}${n > 0 ? ` · ${n} record${n === 1 ? '' : 's'}` : ' · no records yet'}`}
            className={`rounded-full px-2 py-0.5 text-xs font-medium ${n > 0 ? 'bg-lightprimary text-primary' : ok ? 'bg-slate-100 text-slate-500' : 'bg-slate-100 text-slate-300'} hover:ring-1 hover:ring-primary`}
          >
            {label}{n > 0 ? `·${n}` : ''}
          </button>
        )
      })}
    </span>
  )
}

// Survey types this member can actually take (birth date + sex, §8).
function eligibleTypes(mem) {
  return SURVEY_TYPES.filter(() => eligibility(mem).ok)
}

// Offline-first collection workspace (BHW). Downloaded barangay records live
// here for update/add/survey with no connection; the sync section pushes the
// local queue, and synced rows are deleted from on-device storage.
// Stable tree key: server id once synced, temp q:<outboxId> ref while queued.
const rowKey = (r) => r?.serverId ?? `q:${r?._outboxId}`

export function OfflinePage() {
  const { user } = useAuth()
  const slug = roleSlug(user)
  const qc = useQueryClient()
  const toast = useToast()

  // Assignment (locked barangay/purok), live with offline fallback.
  const { data: me } = useQuery({ queryKey: ['me'], queryFn: async () => (await api.get('/me')).data.data })
  const { data: barangays } = useQuery({ queryKey: ['barangays'], queryFn: async () => (await api.get('/barangays')).data.data })
  const { data: refData } = useQuery({ queryKey: ['reference'], queryFn: async () => (await api.get('/reference-data')).data.data })
  const ownBarangays = useMemo(() => {
    const live = me?.barangays || []
    return live.length ? live : cachedAssignment()
  }, [me])
  const waterSources = refData?.water_source_types || []
  const lockedToOwn = slug === 'bhw' && ownBarangays.length > 0

  // Cached (downloaded) records.
  const { data: cachedFams } = useQuery({ queryKey: ['cache-families'], queryFn: () => allRows('families') })
  const { data: cachedHhs } = useQuery({ queryKey: ['cache-households'], queryFn: () => allRows('households') })
  const { data: cachedMems } = useQuery({ queryKey: ['cache-members'], queryFn: () => allRows('members') })
  const { data: cacheDew } = useQuery({ queryKey: ['cache-service', 'deworming'], queryFn: () => allRows('deworming') })
  const { data: cacheVit } = useQuery({ queryKey: ['cache-service', 'vitamin_a'], queryFn: () => allRows('vitaminA') })
  const { data: cacheFp } = useQuery({ queryKey: ['cache-service', 'family_planning'], queryFn: () => allRows('familyPlanning') })

  // Server-side service rows for the expanded household (fresh counts when
  // online). Cached + queued rows cover the offline case; server ids dedupe.
  const [hhSvc, setHhSvc] = useState({})
  const [expandedHh, setExpandedHh] = useState(null)
  useEffect(() => {
    if (!expandedHh || typeof expandedHh !== 'number' || !navigator.onLine) return
    let alive = true
    ;(async () => {
      try {
        const [dew, vit, fp] = await Promise.all([
          api.get('/deworming', { params: { type: 'deworming', family_id: expandedHh, per_page: 200 } }).then((r) => r.data.data),
          api.get('/deworming', { params: { type: 'vitamin_a', family_id: expandedHh, per_page: 200 } }).then((r) => r.data.data),
          api.get('/deworming', { params: { type: 'family_planning', family_id: expandedHh, per_page: 200 } }).then((r) => r.data.data),
        ])
        if (alive) setHhSvc((m) => ({ ...m, [expandedHh]: { deworming: dew, vitamin_a: vit, family_planning: fp } }))
      } catch { /* offline: cached + queued rows still shown */ }
    })()
    return () => { alive = false }
  }, [expandedHh])

  const ENTITY_TO_TYPE = { familyPlanning: 'family_planning' }
  // Per-member record counts across server + offline copy + queue (deduped).
  // Keys may be numeric server ids or q:<id> temp refs for unsynced rows.
  const svcCounts = (householdServerId, memberRef) => {
    const out = {}
    const cachedByType = { family_planning: cacheFp || [] }
    const serverByType = hhSvc[householdServerId] || {}
    const pending = (outbox || []).filter((o) => o.synced === SYNC.PENDING)
    const deleted = new Set(
      pending.filter((o) => o.op === 'delete' && o.entity === 'familyPlanning').map((o) => o.payload?.serverId),
    )
    const queued = pending.filter((o) => o.op === 'create' && o.payload?.member_id === memberRef)
    for (const t of ['family_planning']) {
      const serverIds = new Set(((serverByType[t] || []).filter((d) => d.member_id === memberRef && !deleted.has(d.id))).map((d) => d.id))
      let n = serverIds.size
      n += cachedByType[t].filter((d) => d.memberServerId === memberRef && !serverIds.has(d.serverId) && !deleted.has(d.serverId)).length
      n += queued.filter((o) => ENTITY_TO_TYPE[o.entity] === t).length
      out[t] = n
    }
    return out
  }
  const [lastPreload, setLastPreload] = useState(null)
  const [preloading, setPreloading] = useState(false)
  // Targeted single-household download (§12): the common case after a
  // submission is sent back is correcting one record, not re-pulling a barangay.
  const [hhQuery, setHhQuery] = useState('')
  const [hhMatches, setHhMatches] = useState([])
  const [hhSearched, setHhSearched] = useState(false)
  const [hhSearching, setHhSearching] = useState(false)
  const [pulling, setPulling] = useState(null)
  useEffect(() => { getMeta('lastPreload').then(setLastPreload) }, [])

  // Outbox queue. Synced rows are deleted outright, so everything here is
  // either still pending or parked for review after a rejection.
  const { data: outbox } = useQuery({ queryKey: ['outbox-pending'], queryFn: () => db.outbox.toArray() })
  // Refreshing record-derived queries after a push is handled once, app-wide by
  // SyncInvalidator in app/providers.jsx — so syncing from here also updates
  // /households and /submissions, and syncing from those pages updates this one.
  const pending = (outbox || []).filter((o) => o.synced === SYNC.PENDING)
  // Rows the server rejected outright — they will fail again on every sync,
  // so they wait here for a retry or discard instead of looping silently.
  const attention = (outbox || []).filter((o) => o.synced !== SYNC.PENDING)
  const [busyRow, setBusyRow] = useState(null)
  const [syncOverlay, setSyncOverlay] = useState(null)
  const actOnRow = async (row, action) => {
    setBusyRow(row.id)
    try {
      if (action === 'discard') {
        await discardItem(row.id)
        toast.info('Removed from the queue. The on-device copy is unchanged.')
      } else {
        const r = await retryItem(row.id)
        if (r.ok) {
          // A retried CREATE has no server id locally yet, so it still needs
          // the re-download that the normal sync path does for creates.
          await refreshAfterSync(!!r.created)
          toast.success('Re-queued and sent.')
        } else toast.error(r.message || 'Still rejected — fix the record first.')
      }
      qc.invalidateQueries({ queryKey: ['outbox-pending'] })
    } finally {
      setBusyRow(null)
    }
  }

  const [q, setQ] = useState('')
  const [, setExpandedFam] = useState(null)

  // Queued (unsynced) creates merged into the tree so on-device work is
  // visible immediately. They carry no server id: display-only until synced.
  const queuedCreates = useMemo(
    () => (outbox || []).filter((o) => o.synced === SYNC.PENDING && o.op === 'create'),
    [outbox],
  )
  const allFams = useMemo(() => ([
    ...queuedCreates.filter((o) => o.entity === 'family').map((o) => ({
      serverId: null, _queued: true, _outboxId: o.id,
      family_name: o.payload.household_name ?? o.payload.family_name, householdNo: o.payload.household_no || '',
      purok: o.payload.purok, calendarYear: o.payload.calendar_year,
      water_sanitation: o.payload.water_sanitation, waterSourceId: o.payload.water_source_id ?? null,
      barangayId: o.payload.barangay_id,
      sanitation: Array.isArray(o.payload.sanitation) ? o.payload.sanitation : [],
      barangayName: [...ownBarangays, ...(barangays || [])].find((b) => String(b.id) === String(o.payload.barangay_id))?.name || '',
    })),
    ...(cachedFams || []),
  ]), [queuedCreates, cachedFams, ownBarangays, barangays])
  const hhByFam = useMemo(() => {
    const m = new Map()
    const put = (key, row) => {
      if (!m.has(key)) m.set(key, [])
      m.get(key).push(row)
    }
    for (const h of (cachedHhs || [])) put(h.familyServerId, h)
    for (const o of queuedCreates.filter((o) => o.entity === 'household')) {
      const p = o.payload
      const parent = p.household_id ?? p.family_id
      put(parent, {
        serverId: null, _queued: true, _outboxId: o.id, familyServerId: parent,
        householdNo: '', householdName: p.family_name ?? p.household_name, is4ps: !!p.is_4ps,
      })
    }
    return m
  }, [cachedHhs, queuedCreates])
  const memByHh = useMemo(() => {
    const m = new Map()
    const put = (key, row) => {
      if (!m.has(key)) m.set(key, [])
      m.get(key).push(row)
    }
    for (const x of (cachedMems || [])) put(x.householdServerId, x)
    for (const o of queuedCreates.filter((o) => o.entity === 'member')) {
      const p = o.payload
      const parent = p.family_id ?? p.household_id
      put(parent, {
        serverId: null, _queued: true, _outboxId: o.id, householdServerId: parent,
        firstName: p.first_name, middleName: p.middle_name || '', lastName: p.last_name,
        birthDate: String(p.birth_date || '').slice(0, 10), sex: p.sex, relationship: p.relationship,
        civilStatus: p.civil_status, philhealthId: p.philhealth_id || '', isHead: !!p.is_head,
      })
    }
    return m
  }, [cachedMems, queuedCreates])

  // Family Planning is mandatory for every eligible WRA woman before her
  // household can sync. The gate below reads the same three sources the rest
  // of Data Collection shows: queued surveys, the downloaded copy, and the
  // server rows of an expanded family.
  const currentYear = new Date().getFullYear()
  const localMembers = useMemo(() => {
    const rows = (cachedMems || []).map((m) => ({ ...m, _ref: rowKey(m) }))
    for (const o of queuedCreates.filter((o) => o.entity === 'member')) {
      const p = o.payload
      rows.push({
        serverId: null, _outboxId: o.id, _ref: `q:${o.id}`,
        firstName: p.first_name, lastName: p.last_name,
        birthDate: String(p.birth_date || '').slice(0, 10), sex: p.sex,
        householdServerId: p.family_id ?? p.household_id,
      })
    }
    return rows
  }, [cachedMems, queuedCreates])
  const fpSurveyCoverage = useMemo(() => {
    const have = new Set()
    const deleted = new Set()
    for (const o of (outbox || [])) {
      if (o.synced !== SYNC.PENDING || o.entity !== 'familyPlanning') continue
      if (o.op === 'delete' && o.payload?.serverId != null) deleted.add(o.payload.serverId)
      if (o.op === 'create' && +o.payload?.calendar_year === currentYear && o.payload?.member_id != null) {
        have.add(String(o.payload.member_id))
      }
    }
    for (const d of (cacheFp || [])) {
      if (+d.calendarYear === currentYear && !deleted.has(d.serverId)) have.add(String(d.memberServerId))
    }
    for (const hh of Object.values(hhSvc)) {
      for (const d of (hh.family_planning || [])) {
        if (+d.calendar_year === currentYear && !deleted.has(d.id)) have.add(String(d.member_id))
      }
    }
    return have
  }, [outbox, cacheFp, hhSvc, currentYear])
  const pendingMemberRefs = useMemo(() => {
    const refs = new Set()
    for (const o of (outbox || [])) {
      if (o.synced !== SYNC.PENDING || o.entity !== 'member') continue
      if (o.op === 'create') refs.add(`q:${o.id}`)
      if (o.op === 'update' && o.payload?.serverId != null) refs.add(String(o.payload.serverId))
    }
    return refs
  }, [outbox])
  const missingFpSurveys = useMemo(() => {
    if (!cachedMems || !cacheFp || !outbox) return []
    return localMembers.filter((m) => (
      pendingMemberRefs.has(String(rowKey(m)))
      && eligibleFamilyPlanning(m.birthDate, m.sex)
      && !fpSurveyCoverage.has(String(rowKey(m)))
    ))
  }, [cachedMems, cacheFp, outbox, localMembers, pendingMemberRefs, fpSurveyCoverage])
  const blockedByMissingSurveys = (members) => {
    if (!members.length) return false
    const names = members.slice(0, 3).map((m) => `${m.firstName} ${m.lastName}`.trim()).join(', ')
    const more = members.length > 3 ? ` and ${members.length - 3} more` : ''
    toast.error(`Family Planning survey required before syncing (${currentYear}): ${names}${more}.`)
    return true
  }

  const filteredFams = useMemo(() => {
    const s = q.trim().toLowerCase()
    if (!s) return allFams
    return allFams.filter((f) => {
      if (f.family_name?.toLowerCase().includes(s)) return true
      const hhs = hhByFam.get(rowKey(f)) || []
      if (hhs.some((h) => h.householdNo?.toLowerCase().includes(s) || h.householdName?.toLowerCase().includes(s))) return true
      return hhs.some((h) => (memByHh.get(rowKey(h)) || []).some((x) => `${x.firstName} ${x.lastName}`.toLowerCase().includes(s)))
    })
  }, [allFams, hhByFam, memByHh, q])

  // ---- forms ----
  const famModal = useModal()
  const hhModal = useModal()
  const memModal = useModal()
  const surveyModal = useModal()
  const [editFam, setEditFam] = useState(null)
  const [famForm, setFamForm] = useState({ family_name: '', household_no: '', purok: '', calendar_year: new Date().getFullYear(), water_sanitation: 'Improved', water_source_id: '', barangay_id: '', sanitation: [] })
  const [targetFamily, setTargetFamily] = useState(null)
  const [editHh, setEditHh] = useState(null)
  const [hform, setHform] = useState({ household_no: '', household_name: '', is_4ps: false })
  const [targetHousehold, setTargetHousehold] = useState(null)
  const [editMember, setEditMember] = useState(null)
  const [mform, setMform] = useState(EMPTY_MEMBER)
  const [surveyMember, setSurveyMember] = useState(null)
  const [surveyType, setSurveyType] = useState('family_planning')
  const [editSurvey, setEditSurvey] = useState(null) // record being corrected, if any
  const [delSurvey, setDelSurvey] = useState(null) // { record, member, type }
  const [deletingSurvey, setDeletingSurvey] = useState(false)
  const [headFam, setHeadFam] = useState(null)
  const [headPick, setHeadPick] = useState('')
  const [recView, setRecView] = useState(null) // { member, type } — existing records modal
  const [sform, setSform] = useState({ calendar_year: new Date().getFullYear(), status: 'User', is_pregnant: false, method_used: '', occupation: '', education: '', number_of_children: 0, monthly_income: '', partner_member_id: '' })

  useEffect(() => {
    if (lockedToOwn && !famForm.barangay_id && ownBarangays[0]) {
      const t = setTimeout(() => {
        setFamForm((f) => (f.barangay_id ? f : { ...f, barangay_id: String(ownBarangays[0].id), purok: ownBarangays[0].pivot?.purok || f.purok }))
      }, 0)
      return () => clearTimeout(t)
    }
  }, [lockedToOwn, ownBarangays, famForm.barangay_id])

  const need = (value, label) => {
    if (value === undefined || value === null || String(value).trim() === '') {
      throw new Error(`${label} is required.`)
    }
  }

  const saveFamily = useMutation({
    // Local-first: Data Collection never talks to the server on save. Every
    // change lands in on-device storage instantly and syncs explicitly.
    // "family" is the local entity name for the top-level Household record.
    mutationFn: async () => {
      const payload = editFam
        ? {
          serverId: editFam.serverId, household_name: famForm.family_name, household_no: famForm.household_no, purok: famForm.purok,
          water_sanitation: famForm.water_sanitation, water_source_id: famForm.water_source_id || null,
          sanitation: famForm.sanitation,
        }
        : {
          household_name: famForm.family_name, household_no: famForm.household_no, purok: famForm.purok, calendar_year: +famForm.calendar_year,
          water_sanitation: famForm.water_sanitation, water_source_id: famForm.water_source_id || null,
          barangay_id: +famForm.barangay_id, sanitation: famForm.sanitation,
        }
      const isEdit = !!editFam
      need(payload.household_name, 'Household name')
      need(payload.household_no, 'Household number')
      if (!isEdit) { need(famForm.purok, 'Purok'); need(famForm.barangay_id, 'Barangay') }
      if (editFam?._queued) {
        // Not yet synced: patch the queued create in place.
        await patchQueuedCreate(editFam._outboxId, {
          household_name: famForm.family_name, household_no: famForm.household_no, purok: famForm.purok, calendar_year: +famForm.calendar_year,
          water_sanitation: famForm.water_sanitation, water_source_id: famForm.water_source_id || null,
          sanitation: famForm.sanitation,
        })
      } else if (isEdit) {
        await queueUpdate('family', payload)
      } else {
        await queueOp('family', 'create', payload)
      }
      return { offline: true, payload, isEdit }
    },
    onSuccess: async ({ offline, payload, isEdit }) => {
      if (isEdit && payload.serverId != null) {
        await mirrorRow('families', payload.serverId, {
          family_name: payload.household_name, householdNo: payload.household_no, purok: payload.purok,
          water_sanitation: payload.water_sanitation, waterSourceId: payload.water_source_id ?? null,
          sanitation: payload.sanitation,
        })
        qc.invalidateQueries({ queryKey: ['cache-families'] })
      } else {
        qc.invalidateQueries({ queryKey: ['local-families'] })
      }
      qc.invalidateQueries({ queryKey: ['outbox-pending'] })
      qc.invalidateQueries({ queryKey: ['families'] })
      famModal.close(); setEditFam(null)
      if (offline) toast.info('Stored on this device — will sync when online.')
      else toast.success(isEdit ? 'Household updated.' : 'Household saved.')
    },
    onError: (e) => toast.error(e.response?.data?.message || e.message || 'Failed to save household.'),
  })

  const saveHousehold = useMutation({
    // "household" is the local entity name for the child Family record.
    mutationFn: async () => {
      const payload = editHh
        ? { serverId: editHh.serverId, family_name: hform.household_name, is_4ps: !!hform.is_4ps }
        : { household_id: rowKey(targetFamily), family_name: hform.household_name, is_4ps: !!hform.is_4ps }
      const isEdit = !!editHh
      need(payload.family_name, 'Family name')
      if (editHh?._queued) {
        await patchQueuedCreate(editHh._outboxId, {
          family_name: payload.family_name, is_4ps: payload.is_4ps,
        })
      } else if (isEdit) {
        await queueUpdate('household', payload)
        await mirrorRow('households', payload.serverId, {
          householdName: payload.family_name, is4ps: !!payload.is_4ps,
        })
      } else {
        await queueOp('household', 'create', { ...payload, household_id: rowKey(targetFamily) })
      }
      return { offline: true, payload, isEdit }
    },
    onSuccess: async ({ offline, isEdit }) => {
      qc.invalidateQueries({ queryKey: ['outbox-pending'] })
      qc.invalidateQueries({ queryKey: ['households'] })
      qc.invalidateQueries({ queryKey: ['cache-households'] })
      hhModal.close(); setEditHh(null); setTargetFamily(null)
      if (offline) toast.info('Stored on this device — will sync when online.')
      else toast.success(isEdit ? 'Family updated.' : 'Family saved.')
    },
    onError: (e) => toast.error(e.response?.data?.message || e.message || 'Failed to save family.'),
  })

  const saveMember = useMutation({
    mutationFn: async () => {
      const payload = editMember
        ? { serverId: editMember.serverId, ...mform }
        : { family_id: rowKey(targetHousehold), ...mform }
      const isEdit = !!editMember
      need(payload.first_name, 'First name')
      need(payload.last_name, 'Last name')
      need(payload.birth_date, 'Birth date')
      need(payload.relationship, 'Relationship')
      const mirrorPatch = {
        firstName: payload.first_name, middleName: payload.middle_name || '',
        lastName: payload.last_name, birthDate: String(payload.birth_date || '').slice(0, 10), sex: payload.sex,
        relationship: payload.relationship, civilStatus: payload.civil_status,
        philhealthId: payload.philhealth_id ?? payload.philhealthId ?? '',
      }
      if (editMember?._queued) {
        await patchQueuedCreate(editMember._outboxId, {
          first_name: payload.first_name, middle_name: payload.middle_name || '',
          last_name: payload.last_name, birth_date: mirrorPatch.birthDate, sex: payload.sex,
          relationship: payload.relationship, civil_status: payload.civil_status,
          philhealth_id: mirrorPatch.philhealthId,
        })
      } else if (isEdit) {
        await queueUpdate('member', payload)
        await mirrorRow('members', payload.serverId, mirrorPatch)
      } else {
        await queueOp('member', 'create', payload)
      }
      return { offline: true, payload, isEdit }
    },
    onSuccess: async ({ offline, isEdit }) => {
      qc.invalidateQueries({ queryKey: ['outbox-pending'] })
      qc.invalidateQueries({ queryKey: ['members'] })
      qc.invalidateQueries({ queryKey: ['cache-members'] })
      memModal.close(); setEditMember(null); setTargetHousehold(null); setMform(EMPTY_MEMBER)
      if (offline) toast.info('Stored on this device — will sync when online.')
      else toast.success(isEdit ? 'Family member updated.' : 'Family member saved.')
    },
    onError: (e) => toast.error(e.response?.data?.message || e.message || 'Failed to save family member.'),
  })

  const EMPTY_SURVEY = (year = new Date().getFullYear()) => ({
    calendar_year: year, status: 'User', is_pregnant: false, method_used: '', occupation: '',
    education: '', number_of_children: 0, monthly_income: '', partner_member_id: '',
  })

  const saveSurvey = useMutation({
    mutationFn: async () => {
      const fields = {
        status: sform.status,
        is_pregnant: !!sform.is_pregnant,
        method_used: sform.method_used || null,
        occupation: sform.occupation || null,
        education: sform.education || null,
        number_of_children: +sform.number_of_children || 0,
        monthly_income: sform.monthly_income === '' ? null : sform.monthly_income,
        partner_member_id: sform.partner_member_id === '' || sform.partner_member_id == null
          ? null
          : (Number.isNaN(+sform.partner_member_id) ? sform.partner_member_id : +sform.partner_member_id),
      }
      const label = `${surveyMember.firstName} ${surveyMember.lastName}`
      // Correcting a survey that has not reached the server yet: patch the
      // queued create so the first push carries the corrected values.
      if (editSurvey?._outboxId) {
        await patchQueuedCreate(editSurvey._outboxId, fields)
        return { mode: 'corrected' }
      }
      // Correcting a synced, unofficial survey: coalesced update, same queue
      // the household edits use. The server refuses this once PHN-received.
      if (editSurvey?.serverId != null || editSurvey?._serverId != null) {
        const serverId = editSurvey.serverId ?? editSurvey._serverId
        // member_id keeps the queued edit attributable to its family card, so
        // that family's Sync button (famPendingIds) enables after a correction.
        await queueUpdate('familyPlanning', {
          serverId, member_id: surveyMember._ref ?? surveyMember.serverId, ...fields,
        })
        await mirrorRow('familyPlanning', serverId, {
          status: fields.status, isPregnant: fields.is_pregnant, methodUsed: fields.method_used || '',
          occupation: fields.occupation || '', education: fields.education || '',
          children: fields.number_of_children, income: fields.monthly_income,
          partnerMemberId: fields.partner_member_id,
        })
        return { mode: 'updated' }
      }
      await queueOp(OUTBOX_ENTITY[surveyType], 'create', {
        member_id: surveyMember._ref ?? surveyMember.serverId,
        calendar_year: +sform.calendar_year,
        ...fields,
        type: surveyType,
        member_label: label,
      })
      return { mode: 'created' }
    },
    onSuccess: async ({ mode }) => {
      qc.invalidateQueries({ queryKey: ['outbox-pending'] })
      qc.invalidateQueries({ queryKey: ['service'] })
      qc.invalidateQueries({ queryKey: ['cache-service'] })
      qc.invalidateQueries({ queryKey: ['local-service'] })
      surveyModal.close(); setSurveyMember(null); setEditSurvey(null)
      if (mode === 'updated' || mode === 'corrected') toast.info('Survey updated on this device — will sync when online.')
      else toast.info('Survey stored on this device — will sync when online.')
    },
    onError: (e) => toast.error(e.response?.data?.message || e.message || 'Failed to save survey.'),
  })

  // After pushing changes, quietly refresh the on-device copy so new
  // server ids and applied edits converge without a manual re-download.
  // Only CREATES need this — they have no server id until pushed, so the local
  // copy can't know them. Updates were already mirrored at save time, and a
  // full re-download is 6 requests with 120s timeouts — far too heavy to run
  // after someone corrects a single member on a rural connection.
  const refreshAfterSync = async (created) => {
    if (!created || !navigator.onLine) return
    try {
      const r = await downloadOfflineCopy()
      setLastPreload(r.stamp)
      refreshCaches()
    } catch { /* keep existing copy; next download refreshes */ }
  }

  const syncAll = useMutation({
    mutationFn: async () => {
      if (blockedByMissingSurveys(missingFpSurveys)) return { blocked: true }
      setSyncOverlay({ done: 0, total: pending.length, failed: 0 })
      const result = await syncOutbox((p) => setSyncOverlay({ done: p.ok + p.failed, total: p.total, failed: p.failed }))
      // The push is finished; the follow-up re-download must not look like
      // stalled syncing.
      setSyncOverlay(null)
      return result
    },
    onSuccess: async ({ blocked, ok, failed, created, total, errors }) => {
      if (blocked) return
      qc.invalidateQueries({ queryKey: ['outbox-pending'] })
      if (total === 0) { toast.info('Nothing waiting to sync.'); return }
      await refreshAfterSync(created)
      if (failed > 0) toast.error(`${ok} synced, ${failed} need review.${errors?.[0] ? ` First error: ${errors[0]}` : ''}`)
      else toast.success(`Synced ${ok} record${ok === 1 ? '' : 's'} — cleared from this device.`)
    },
    onError: () => toast.error('Sync failed — check connection and try again.'),
    onSettled: () => setSyncOverlay(null),
  })

  const searchHouseholds = async () => {
    const q = hhQuery.trim()
    if (q.length < 2) return
    setHhSearching(true)
    try {
      const rows = (await api.get('/households', { params: { search: q, per_page: 20 } })).data.data
      setHhMatches(rows || [])
      setHhSearched(true)
    } catch (e) {
      toast.error(e.response?.data?.message || 'Search failed — check connection.')
    } finally {
      setHhSearching(false)
    }
  }

  const pullHousehold = async (row) => {
    setPulling(row.id)
    try {
      const r = await downloadHouseholdCopy(row.id)
      setLastPreload(r.stamp)
      refreshCaches()
      const svc = r.services || {}
      const extra = ['deworming', 'vitamin_a', 'family_planning'].reduce((n, k) => n + (svc[k] || 0), 0)
      toast.success(`Saved ${row.household_no || row.household_name} — ${r.members} family members, ${extra} service records.`)
    } catch (e) {
      toast.error(e.response?.data?.message || 'Could not save this family for offline use.')
    } finally {
      setPulling(null)
    }
  }

  const openFamCreate = () => {    setEditFam(null)
    setFamForm({
      family_name: '', household_no: '', purok: lockedToOwn ? (ownBarangays[0]?.pivot?.purok || '') : '',
      calendar_year: new Date().getFullYear(), water_sanitation: 'Improved', water_source_id: '',
      barangay_id: lockedToOwn && ownBarangays[0] ? String(ownBarangays[0].id) : '',
      sanitation: [],
    })
    famModal.openModal()
  }
  const openHhCreate = (fam) => {
    setEditHh(null); setTargetFamily(fam)
    setHform({ household_name: '', is_4ps: false })
    hhModal.openModal()
  }
  const openMemCreate = (hh) => {
    setEditMember(null); setTargetHousehold(hh); setMform(EMPTY_MEMBER)
    memModal.openModal()
  }
  const openSurvey = (mem, hhKey) => {
    const mRef = rowKey(mem)
    const year = new Date().getFullYear()
    const sameYear = (y) => +y === year
    // One survey per member per year: if one already exists, correct it rather
    // than trying a duplicate create the server would reject.
    const queuedExisting = (outbox || []).find((o) => o.synced === SYNC.PENDING && o.op === 'create'
      && o.entity === 'familyPlanning' && o.payload?.member_id === mRef && sameYear(o.payload?.calendar_year))
    const serverExisting = ((hhSvc[hhKey] || {}).family_planning || [])
      .find((d) => d.member_id === mem.serverId && sameYear(d.calendar_year))
    const cachedExisting = (cacheFp || [])
      .find((d) => d.memberServerId === mem.serverId && sameYear(d.calendarYear))
    if (queuedExisting) {
      startEditSurvey({ ...mem, _ref: mRef }, { ...queuedExisting.payload, _outboxId: queuedExisting.id }, 'family_planning')
      return
    }
    if (serverExisting?.official || cachedExisting?.official) {
      toast.info(`The ${year} family planning survey for this member is already official and locked.`)
      return
    }
    if (serverExisting) {
      startEditSurvey({ ...mem, _ref: mRef }, { ...serverExisting, _serverId: serverExisting.id }, 'family_planning')
      return
    }
    if (cachedExisting) {
      startEditSurvey({ ...mem, _ref: mRef }, {
        ...cachedExisting, _serverId: cachedExisting.serverId,
        calendar_year: cachedExisting.calendarYear, is_pregnant: cachedExisting.isPregnant,
        method_used: cachedExisting.methodUsed, number_of_children: cachedExisting.children,
        monthly_income: cachedExisting.income, partner_member_id: cachedExisting.partnerMemberId,
        official: false,
      }, 'family_planning')
      return
    }
    setSurveyMember({ ...mem, _ref: mRef, _hhKey: hhKey })
    setEditSurvey(null)
    setSurveyType('family_planning')
    setSform(EMPTY_SURVEY())
    surveyModal.openModal()
  }
  const recModal = useModal()
  const clearModal = useModal()
  const [clearing, setClearing] = useState(false)
  const [delFam, setDelFam] = useState(null)
  const [deletingFam, setDeletingFam] = useState(false)
  const [delMember, setDelMember] = useState(null)
  const [deletingMember, setDeletingMember] = useState(false)
  const [delHh, setDelHh] = useState(null)
  const [deletingHh, setDeletingHh] = useState(false)

  // Delete one family's local records: queued (never-synced) families are
  // discarded outright; synced families lose only their downloaded copy.
  // Server data and pending queue entries for other families are untouched.
  const deleteLocalFamily = async () => {
    const f = delFam
    if (!f) return
    setDeletingFam(true)
    try {
      if (f._queued) {
        await db.outbox.delete(f._outboxId)
      } else {
        const hhRows = await db.households.where('familyServerId').equals(f.serverId).toArray()
        const hhIds = hhRows.map((h) => h.serverId).filter((id) => id != null)
        const memRows = hhIds.length
          ? await db.members.where('householdServerId').anyOf(hhIds).toArray()
          : []
        const memIds = memRows.map((x) => x.serverId).filter((id) => id != null)
        await db.transaction('rw', [db.families, db.households, db.members, db.deworming, db.vitaminA, db.familyPlanning], async () => {
          if (memIds.length) {
            await db.deworming.where('memberServerId').anyOf(memIds).delete()
            await db.vitaminA.where('memberServerId').anyOf(memIds).delete()
            await db.familyPlanning.where('memberServerId').anyOf(memIds).delete()
            await db.members.where('serverId').anyOf(memIds).delete()
          }
          await db.households.where('familyServerId').equals(f.serverId).delete()
          const famRow = await db.families.where('serverId').equals(f.serverId).first()
          if (famRow) await db.families.delete(famRow.id)
        })
      }
      qc.invalidateQueries({ queryKey: ['outbox-pending'] })
      qc.invalidateQueries({ queryKey: ['local-families'] })
      qc.invalidateQueries({ queryKey: ['cache-families'] })
      qc.invalidateQueries({ queryKey: ['cache-households'] })
      qc.invalidateQueries({ queryKey: ['cache-members'] })
      qc.invalidateQueries({ queryKey: ['cache-service'] })
      setDelFam(null)
      toast.success(f._queued ? 'Unsynced household discarded from this device.' : 'Downloaded copy removed. Server records are untouched.')
    } catch {
      toast.error('Could not delete local records.')
    } finally {
      setDeletingFam(false)
    }
  }

  const deleteNestedFamily = async () => {
    const target = delHh
    if (!target) return
    const family = target.family
    setDeletingHh(true)
    try {
      if (family._queued) {
        const familyRef = `q:${family._outboxId}`
        const queuedMembers = await db.outbox
          .filter((o) => o.synced === SYNC.PENDING && o.entity === 'member'
            && (o.payload?.family_id ?? o.payload?.household_id) === familyRef)
          .toArray()
        const memberRefs = queuedMembers.map((o) => `q:${o.id}`)
        const queuedServices = await db.outbox
          .filter((o) => o.synced === SYNC.PENDING
            && ['deworming', 'vitaminA', 'familyPlanning'].includes(o.entity)
            && (memberRefs.includes(o.payload?.member_id) || memberRefs.includes(o.payload?.partner_member_id)))
          .toArray()
        await db.transaction('rw', db.outbox, async () => {
          await db.outbox.delete(family._outboxId)
          for (const row of queuedMembers) await db.outbox.delete(row.id)
          for (const row of queuedServices) await db.outbox.delete(row.id)
        })
      } else if (family.serverId != null) {
        const familyId = family.serverId
        const localMembers = await db.members.where('householdServerId').equals(familyId).toArray()
        const memberIds = localMembers.map((m) => m.serverId).filter((id) => id != null)
        const queuedMembers = await db.outbox
          .filter((o) => o.synced === SYNC.PENDING && o.entity === 'member'
            && (o.payload?.family_id ?? o.payload?.household_id) === familyId)
          .toArray()
        const queuedMemberRefs = queuedMembers.map((o) => `q:${o.id}`)
        const related = await db.outbox
          .filter((o) => {
            if (o.synced !== SYNC.PENDING) return false
            const p = o.payload || {}
            if (o.entity === 'household' && (p.household_id === familyId || p.family_id === familyId || p.serverId === familyId)) return true
            if (o.entity === 'member' && ((p.family_id ?? p.household_id) === familyId || p.householdServerId === familyId || memberIds.includes(p.serverId))) return true
            if (o.entity === 'family' && (memberIds.includes(p.head_member_id) || queuedMemberRefs.includes(p.head_member_id))) return true
            if (['deworming', 'vitaminA', 'familyPlanning'].includes(o.entity)) {
              return memberIds.includes(p.member_id) || queuedMemberRefs.includes(p.member_id)
                || memberIds.includes(p.partner_member_id) || queuedMemberRefs.includes(p.partner_member_id)
            }
            return false
          })
          .toArray()
        await db.transaction('rw', [db.outbox, db.households, db.members, db.deworming, db.vitaminA, db.familyPlanning], async () => {
          for (const row of related) await db.outbox.delete(row.id)
          if (memberIds.length) {
            await db.deworming.where('memberServerId').anyOf(memberIds).delete()
            await db.vitaminA.where('memberServerId').anyOf(memberIds).delete()
            await db.familyPlanning.where('memberServerId').anyOf(memberIds).delete()
            await db.members.where('serverId').anyOf(memberIds).delete()
          }
          const local = await db.households.where('serverId').equals(familyId).first()
          if (local) await db.households.delete(local.id)
        })
        await queueOp('household', 'delete', {
          serverId: familyId,
          familyServerId: family.familyServerId,
          household_label: family.householdName,
        })
      }
      qc.invalidateQueries({ queryKey: ['outbox-pending'] })
      qc.invalidateQueries({ queryKey: ['local-service'] })
      qc.invalidateQueries({ queryKey: ['cache-households'] })
      qc.invalidateQueries({ queryKey: ['cache-members'] })
      qc.invalidateQueries({ queryKey: ['cache-service'] })
      setDelHh(null)
      toast.info(family._queued
        ? 'Unsynced family discarded from this device.'
        : 'Family removed on this device — will sync when online.')
    } catch {
      toast.error('Could not delete this family.')
    } finally {
      setDeletingHh(false)
    }
  }
  const deleteFamilyMember = async () => {
    const target = delMember
    if (!target) return
    const member = target.member
    setDeletingMember(true)
    try {
      if (member._queued) {
        const ref = `q:${member._outboxId}`
        const related = await db.outbox
          .filter((o) => o.synced === SYNC.PENDING && (o.payload?.member_id === ref || o.payload?.partner_member_id === ref))
          .toArray()
        await db.transaction('rw', db.outbox, async () => {
          await db.outbox.delete(member._outboxId)
          for (const row of related) {
            if (row.id !== member._outboxId) await db.outbox.delete(row.id)
          }
        })
      } else if (member.serverId != null) {
        const mid = member.serverId
        const related = await db.outbox
          .filter((o) => o.synced === SYNC.PENDING && (
            (o.entity === 'member' && o.payload?.serverId === mid) ||
            (o.entity === 'family' && o.payload?.head_member_id === mid) ||
            (['deworming', 'vitaminA', 'familyPlanning'].includes(o.entity)
              && (o.payload?.member_id === mid || o.payload?.partner_member_id === mid))
          ))
          .toArray()
        await db.transaction('rw', [db.outbox, db.members, db.deworming, db.vitaminA, db.familyPlanning], async () => {
          for (const row of related) await db.outbox.delete(row.id)
          await db.deworming.where('memberServerId').equals(mid).delete()
          await db.vitaminA.where('memberServerId').equals(mid).delete()
          await db.familyPlanning.where('memberServerId').equals(mid).delete()
          const local = await db.members.where('serverId').equals(mid).first()
          if (local) await db.members.delete(local.id)
        })
        await queueOp('member', 'delete', {
          serverId: mid,
          householdServerId: member.householdServerId,
          member_label: `${member.firstName} ${member.lastName}`.trim(),
        })
      }
      qc.invalidateQueries({ queryKey: ['outbox-pending'] })
      qc.invalidateQueries({ queryKey: ['local-service'] })
      qc.invalidateQueries({ queryKey: ['cache-members'] })
      qc.invalidateQueries({ queryKey: ['cache-service'] })
      setDelMember(null)
      toast.info(member._queued
        ? 'Unsynced family member discarded from this device.'
        : 'Family member removed on this device — will sync when online.')
    } catch {
      toast.error('Could not delete this family member.')
    } finally {
      setDeletingMember(false)
    }
  }
  const openRecords = (mem, type) => {
    setRecView({ member: mem, type })
    recModal.openModal()
  }
  // Correct an existing survey. The records modal only offers this for rows the
  // PHN has not received yet; a received row stays read-only.
  const startEditSurvey = (member, row, type) => {
    setSurveyMember({ ...member, _ref: member._ref ?? member.serverId })
    setSurveyType(type)
    setEditSurvey(row)
    setSform({
      calendar_year: row.calendar_year ?? row.calendarYear ?? new Date().getFullYear(),
      status: row.status || 'User',
      is_pregnant: !!(row.is_pregnant ?? row.isPregnant),
      method_used: row.method_used ?? row.methodUsed ?? '',
      occupation: row.occupation || '',
      education: row.education || '',
      number_of_children: row.number_of_children ?? row.children ?? 0,
      monthly_income: row.monthly_income ?? row.income ?? '',
      partner_member_id: row.partner_member_id ?? row.partnerMemberId ?? '',
    })
    recModal.close(); setRecView(null)
    surveyModal.openModal()
  }
  const confirmDeleteSurvey = async () => {
    const target = delSurvey
    if (!target?.record || target.record.official) return
    setDeletingSurvey(true)
    try {
      const row = target.record
      if (row._outboxId) {
        await db.outbox.delete(row._outboxId)
      } else {
        const id = row._serverId ?? row.serverId ?? row.id
        await db.familyPlanning.where('serverId').equals(id).delete().catch(() => {})
        await queueOp('familyPlanning', 'delete', {
          serverId: id, member_id: target.member?._ref ?? target.member?.serverId,
        })
      }
      qc.invalidateQueries({ queryKey: ['outbox-pending'] })
      qc.invalidateQueries({ queryKey: ['cache-service'] })
      qc.invalidateQueries({ queryKey: ['local-service'] })
      setDelSurvey(null)
      toast.info('Survey deleted on this device — will sync when online.')
    } catch {
      toast.error('Could not delete this survey.')
    } finally {
      setDeletingSurvey(false)
    }
  }
  const surveyElig = eligibility(surveyMember)

  const hhMembers = (hhId) => memByHh.get(hhId) || []
  const famMembers = (famId) => (hhByFam.get(famId) || []).flatMap((h) => memByHh.get(rowKey(h)) || [])
  // Headship is the member's isHead flag (one per family); relationship is free text.
  const headOf = (f) => famMembers(rowKey(f)).find((x) => x.isHead)
  const headName = (f) => {
    const hd = headOf(f)
    return hd ? `${hd.firstName} ${hd.lastName}` : null
  }

  // Pending outbox rows attributable to one family card: its own updates,
  // its households, their members, and those members' surveys — following
  // both numeric server ids and q:<id> temp refs of unsynced rows.
  const famPendingIds = (famRow) => {
    const out = (outbox || []).filter((o) => o.synced === SYNC.PENDING)
    // Survey updates/deletes queued before member_id travelled with them can
    // only be attributed through the cached copy's record -> member mapping.
    const surveyMemberById = new Map((cacheFp || []).map((r) => [r.serverId, r.memberServerId]))
    const ids = []
    const visit = (id) => {
      if (ids.includes(id)) return
      ids.push(id)
      const ref = `q:${id}`
      for (const o of out) {
        const p = o.payload || {}
        if ([p.family_id, p.household_id, p.member_id, p.partner_member_id].includes(ref)) visit(o.id)
      }
    }
    if (famRow._queued) {
      visit(famRow._outboxId)
    } else {
      const fid = famRow.serverId
      const hhIds = new Set(
        ((hhByFam.get(fid) || []).filter((h) => h.serverId != null)).map((h) => h.serverId),
      )
      const memIds = new Set()
      for (const hid of hhIds) {
        for (const x of (memByHh.get(hid) || [])) if (x.serverId != null) memIds.add(x.serverId)
      }
      for (const o of out) {
        const p = o.payload || {}
        if (
          (o.entity === 'family' && p.serverId === fid) ||
          (o.entity === 'household' && (p.household_id === fid || p.family_id === fid || p.familyServerId === fid || hhIds.has(p.serverId))) ||
          (o.entity === 'member' && (hhIds.has(p.family_id ?? p.household_id) || memIds.has(p.serverId) || hhIds.has(p.householdServerId))) ||
          (['deworming', 'vitaminA', 'familyPlanning'].includes(o.entity) && memIds.has(
            p.member_id ?? (o.entity === 'familyPlanning' ? surveyMemberById.get(p.serverId) : undefined),
          ))
        ) visit(o.id)
      }
    }
    return ids
  }
  const [syncingFam, setSyncingFam] = useState(null)
  const syncFamily = async (famRow) => {
    const key = rowKey(famRow)
    const ids = famPendingIds(famRow)
    if (!ids.length) return
    const familyKeys = new Set(famMembers(key).map((m) => String(rowKey(m))))
    const familyMissing = missingFpSurveys.filter((m) => familyKeys.has(String(rowKey(m))))
    if (blockedByMissingSurveys(familyMissing)) return
    // Dependency order: family → household → member → survey.
    const rank = (id) => {
      const o = (outbox || []).find((x) => x.id === id)
      return { family: 0, household: 1, member: 2 }[o?.entity] ?? 3
    }
    ids.sort((a, b) => rank(a) - rank(b))
    setSyncingFam(key)
    setSyncOverlay({ title: 'Syncing record', done: 0, total: ids.length, failed: 0 })
    let ok = 0, failed = 0, created = 0
    let firstError = ''
    try {
      for (const id of ids) {
        const r = await syncOne(id)
        if (r.ok) { ok++; if (r.created) created++ }
        else { failed++; if (!firstError && r.message) firstError = r.message }
        setSyncOverlay({ title: 'Syncing record', done: ok + failed, total: ids.length, failed })
      }
      setSyncOverlay(null)
      qc.invalidateQueries({ queryKey: ['outbox-pending'] })
      await refreshAfterSync(created)
      if (failed > 0) toast.error(`${ok} synced, ${failed} need review.${firstError ? ` First error: ${firstError}` : ''}`)
      else toast.success(`Family synced (${ok} record${ok === 1 ? '' : 's'}) — cleared from this device.`)
    } finally {
      setSyncingFam(null)
      setSyncOverlay(null)
    }
  }

  const setFamilyHead = useMutation({
    // Local-first like every Data Collection write: queue + mirror instantly,
    // no server round-trip. A still-queued member carries is_head in its create
    // payload, so the head is applied once that member syncs.
    mutationFn: async ({ family, member }) => {
      // Headship belongs to the child Family, not the top-level Household.
      const childFam = (hhByFam.get(rowKey(family)) || [])
        .find((h) => rowKey(h) === member.householdServerId)
      const members = childFam ? (memByHh.get(rowKey(childFam)) || []) : famMembers(rowKey(family))
      const queuedMembers = members.filter((m) => m._queued)
      const cachedMembers = members.filter((m) => m.serverId != null)
      const markLocal = async () => {
        const mids = cachedMembers.map((m) => m.serverId)
        if (!mids.length) return
        await db.members.where('serverId').anyOf(mids).modify({ isHead: false })
        if (mids.includes(member.serverId)) {
          await db.members.where('serverId').equals(member.serverId).modify({ isHead: true })
        }
      }
      if (!childFam || childFam._queued || member._queued) {
        // A queued member create is the head assignment. Clear the rest.
        for (const m of queuedMembers) {
          await patchQueuedCreate(m._outboxId, { is_head: m._outboxId === member._outboxId })
        }
        await markLocal()
        // Drop an older pending family-head change so it cannot override this.
        if (childFam?.serverId != null) {
          const pendingFamily = (outbox || []).filter((o) => o.synced === SYNC.PENDING
            && o.entity === 'household' && o.op === 'update' && o.payload?.serverId === childFam.serverId
            && o.payload?.head_member_id != null)
          for (const row of pendingFamily) {
            // eslint-disable-next-line no-unused-vars
            const { head_member_id, ...rest } = row.payload
            if (Object.keys(rest).every((k) => k === 'serverId')) await db.outbox.delete(row.id)
            else await db.outbox.update(row.id, { payload: rest })
          }
        }
        return { queued: true }
      }
      // Synced member: the family head update is the API for this.
      await queueUpdate('household', { serverId: childFam.serverId, head_member_id: member.serverId })
      for (const m of queuedMembers) await patchQueuedCreate(m._outboxId, { is_head: false })
      await markLocal()
      return { queued: false }
    },
    onSuccess: async ({ queued }) => {
      qc.invalidateQueries({ queryKey: ['outbox-pending'] })
      qc.invalidateQueries({ queryKey: ['cache-families'] })
      qc.invalidateQueries({ queryKey: ['cache-members'] })
      setHeadFam(null)
      toast.info(queued
        ? 'Household head saved with the family member — it will apply when that member syncs.'
        : 'Household head stored on this device — will sync when online.')
    },
    onError: (e) => toast.error(e.response?.data?.message || e.message || 'Failed to set head.'),
  })
  const openHead = (f) => {
    const current = headOf(f)
    setHeadFam(f)
    setHeadPick(current ? rowKey(current) : '')
  }
  const saveHead = () => {
    if (!headFam) return
    const chosen = famMembers(rowKey(headFam)).find((m) => rowKey(m) === headPick)
    if (chosen) setFamilyHead.mutate({ family: headFam, member: chosen })
  }

  return (
    <div>
      <SyncOverlay
        open={!!syncOverlay}
        title={syncOverlay?.title}
        done={syncOverlay?.done}
        total={syncOverlay?.total}
        failed={syncOverlay?.failed}
      />
      <PageHeader
        title="Data Collection"
        subtitle="Collect households, families, family members, and surveys with no connection — then sync."
        icon={Download}
        crumbs="Home / Data Collection"
        actions={<Badge tone={pending.length ? 'amber' : 'green'}>{pending.length ? `${pending.length} waiting` : 'All synced'}</Badge>}
      />

      {/* Download + sync controls */}
      <div className="grid gap-6 lg:grid-cols-2">
        <Card>
          <h3 className="font-semibold">Offline copy</h3>
          <p className="mt-1 text-sm text-bodytext">
            {lastPreload ? `Downloaded ${new Date(lastPreload).toLocaleString()} · ${(cachedFams || []).length} households` : 'No offline copy yet — download while online.'}
          </p>
          <Button size="sm" className="mt-3" disabled={preloading} onClick={async () => {
            setPreloading(true)
            try {
              const r = await downloadOfflineCopy()
              setLastPreload(r.stamp)
              refreshCaches()
              toast.success(`Saved ${r.households} households (${r.members} family members) for offline use.`)
            } catch (e) { toast.error(e.response?.data?.message || 'Download failed — check connection.') }
            finally { setPreloading(false) }
          }}>
            {preloading ? <><Spinner className="text-white" /> Downloading…</> : <><Download size={15} /> Download my barangay</>}
          </Button>

          {/* Targeted download: when one submission comes back, pull only that
              household instead of re-downloading the whole barangay. */}
          <div className="mt-4 border-t border-ld pt-4">
            <p className="text-sm font-semibold">Download a single family</p>
            <p className="mt-0.5 text-xs text-bodytext">
              Search by family name, then save just that family and its family members for offline editing.
            </p>
            <input
              className={`${inputCls} mt-2`}
              placeholder="Family name…"
              value={hhQuery}
              onChange={(e) => { setHhQuery(e.target.value); setHhMatches([]) }}
              onKeyDown={(e) => { if (e.key === 'Enter') searchHouseholds() }}
              aria-label="Search family to download"
            />
            <Button
              size="sm" variant="outline" className="mt-2"
              disabled={hhSearching || hhQuery.trim().length < 2 || pulling}
              onClick={searchHouseholds}
            >
              {hhSearching ? <><Spinner /> Searching…</> : <><Search size={14} /> Search</>}
            </Button>

            {hhMatches.length > 0 && (
              <ul className="mt-2 divide-y divide-slate-100">
                {hhMatches.map((h) => (
                  <li key={h.id} className="flex items-center justify-between gap-2 py-1.5 text-sm">
                    <span className="min-w-0 text-slate-700">
                      <b className="font-medium">{h.household_no || '—'}</b> {h.household_name}
                      <span className="block truncate text-xs text-bodytext">
                        {(h.families || []).map((f) => f.family_name).join(', ') || 'No families yet'} · {(h.families || []).reduce((n, f) => n + (f.members?.length || 0), 0)} family members
                      </span>
                    </span>
                    <Button
                      size="sm" variant="outline" className="shrink-0"
                      disabled={pulling === h.id}
                      onClick={() => pullHousehold(h)}
                    >
                      {pulling === h.id ? <><Spinner /> Saving…</> : <><Download size={13} /> Save</>}
                    </Button>
                  </li>
                ))}
              </ul>
            )}
            {hhMatches.length === 0 && hhSearched && (
              <p className="mt-2 text-xs text-bodytext">No family matches “{hhQuery}”.</p>
            )}
          </div>
        </Card>
        <Card>
          <div className="flex items-center justify-between">
            <h3 className="font-semibold">Sync queue</h3>
            <Button
              size="sm" disabled={syncAll.isPending || pending.length === 0}
              onClick={() => syncAll.mutate()}
            >
              {syncAll.isPending ? <><Spinner className="text-white" /> Syncing…</> : <><RefreshCw size={15} /> Sync all</>}
            </Button>
          </div>
          <p className="mt-1 text-xs text-bodytext">Synced records are deleted from this device automatically.</p>

          {attention.length > 0 && (
            <div className="mt-3 rounded-lg border border-error/30 bg-red-50 p-3">
              <p className="text-xs font-semibold text-error">
                {attention.length} record{attention.length === 1 ? '' : 's'} need review
              </p>
              <p className="mt-0.5 text-xs text-bodytext">
                The server rejected {attention.length === 1 ? 'this' : 'these'}. Edit the record, then retry — or discard to keep the server's version.
              </p>
              <ul className="mt-2 space-y-1.5">
                {attention.map((o) => (
                  <li key={o.id} className="flex items-start justify-between gap-2 border-t border-red-100 pt-1.5 text-xs">
                    <span className="min-w-0 flex-1">
                      <b className="text-slate-700">{o.entity}</b>
                      {o.payload?.member_label ? ` — ${o.payload.member_label}` : o.payload?.household_name || o.payload?.family_name || ''}
                      <span className="block text-error">{o.lastError || 'Rejected by the server.'}</span>
                    </span>
                    <span className="flex shrink-0 gap-1">
                      <Button size="sm" variant="outline" disabled={busyRow === o.id} onClick={() => actOnRow(o, 'retry')}>Retry</Button>
                      <Button size="sm" variant="outline" disabled={busyRow === o.id} onClick={() => actOnRow(o, 'discard')}>Discard</Button>
                    </span>
                  </li>
                ))}
              </ul>
            </div>
          )}
          {missingFpSurveys.length > 0 && (
            <div className="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3">
              <p className="text-xs font-semibold text-amber-800">Family Planning survey required before sync</p>
              <p className="mt-0.5 text-xs text-bodytext">
                {missingFpSurveys.length} eligible {missingFpSurveys.length === 1 ? 'woman has' : 'women have'} no {currentYear} survey yet.
                Record it for each before syncing.
              </p>
              <ul className="mt-2 space-y-1">
                {missingFpSurveys.slice(0, 5).map((m) => (
                  <li key={rowKey(m)} className="flex items-center justify-between gap-2 text-xs">
                    <span className="truncate text-slate-700">{m.firstName} {m.lastName}</span>
                    <button
                      type="button"
                      onClick={() => openSurvey(m, m.householdServerId)}
                      className="shrink-0 rounded-md border border-ld bg-white px-2 py-1 hover:border-primary hover:text-primary"
                    >
                      Open survey
                    </button>
                  </li>
                ))}
              </ul>
              {missingFpSurveys.length > 5 && (
                <p className="mt-1 text-xs text-bodytext">+{missingFpSurveys.length - 5} more eligible women…</p>
              )}
            </div>
          )}
          <button
            onClick={() => clearModal.openModal()}
            className="mt-2 text-xs text-bodytext underline hover:text-error"
          >
            Clear all data on this device…
          </button>
        </Card>
      </div>

      {/* Downloaded records: update + add + survey */}
      <div className="mt-4 flex flex-wrap items-center justify-between gap-2">
        <h3 className="card-title">Downloaded records</h3>
        <span className="flex gap-2">
          <input className={inputCls} style={{ maxWidth: 280 }} placeholder="Search household, family, or name…" value={q} onChange={(e) => setQ(e.target.value)} aria-label="Search downloaded records" />
          <Button size="sm" onClick={openFamCreate} className="shrink-0 whitespace-nowrap"><Plus size={14} /> Household</Button>
        </span>
      </div>
      {(filteredFams || []).length === 0 && (
        <div className="mt-3 rounded-xl border border-dashed border-ld bg-white p-10 text-center text-sm text-bodytext">
          {q ? 'No downloaded records match.' : 'Nothing downloaded yet — tap “Download my barangay” above while online.'}
        </div>
      )}
      {(filteredFams || []).map((f) => (
        <Card key={f.serverId ?? `q-${f._outboxId}`} className="mb-3 mt-3">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <div>
              <h3 className="font-semibold">{f.family_name} <span className="text-xs font-normal text-bodytext">{f.purok} · {f.calendarYear}</span>
                {f._queued && <Badge tone="amber" className="ml-2">Queued — sync to unlock</Badge>}
              </h3>
              <p className="mt-0.5 text-xs text-bodytext">
                Household No.: <b className="text-slate-800">{f.householdNo || '—'}</b>
                {' · '}Household head: <b className="text-slate-800">{headName(f) || 'not set'}</b>
              </p>
            </div>
            <span className="flex items-center gap-1.5">
              {(() => {
                const n = famPendingIds(f).length
                const syncing = syncingFam === rowKey(f)
                return (
                  <Button
                    size="sm" variant="outline"
                    disabled={n === 0 || syncing}
                    onClick={() => syncFamily(f)}
                    title={n === 0 ? 'Nothing waiting to sync for this household' : 'Queued changes for this household'}
                  >
                    {syncing ? <Spinner /> : <RefreshCw size={14} />} {n > 0 ? 'Sync' : 'Synced'}
                  </Button>
                )
              })()}
              <Button size="sm" variant="outline" onClick={() => openHead(f)} title="Select the household head from its family members">
                <Users size={14} /> {headOf(f) ? 'Change head' : 'Select head'}
              </Button>
              <button onClick={() => {
                setEditFam(f)
                setFamForm({
                  family_name: f.family_name, household_no: f.householdNo || '', purok: f.purok, calendar_year: f.calendarYear,
                  water_sanitation: f.water_sanitation, water_source_id: f.waterSourceId ? String(f.waterSourceId) : '',
                  barangay_id: String(f.barangayId || ''),
                  sanitation: Array.isArray(f.sanitation) ? f.sanitation : [],
                })
                famModal.openModal()
              }} className="rounded-md p-1.5 text-bodytext hover:bg-slate-100 hover:text-primary" aria-label={`Edit ${f.family_name}`}>
                <Pencil size={15} />
              </button>
              <Button size="sm" variant="outline" onClick={() => openHhCreate(f)}><Plus size={14} /> Family</Button>
            </span>
            <button
              onClick={() => setDelFam(f)}
              className="rounded-md p-1.5 text-bodytext hover:bg-lighterror hover:text-error"
              aria-label={f._queued ? `Discard unsynced ${f.family_name}` : `Delete downloaded copy of ${f.family_name}`}
              title={f._queued ? 'Discard this unsynced household' : 'Delete downloaded copy from this device'}
            >
              <Trash2 size={15} />
            </button>
          </div>
          {(hhByFam.get(rowKey(f)) || []).map((h) => {
            const hKey = rowKey(h)
            const expanded = expandedHh === hKey
            return (
            <div key={hKey} className="mb-2 mt-2 rounded-lg border border-ld">
              <div className="flex w-full items-center justify-between px-4 py-3">
                <button onClick={() => { setExpandedHh(expanded ? null : hKey); setExpandedFam(rowKey(f)) }} className="flex flex-1 items-center justify-between text-left">
                  <span className="text-sm"><b>{h.householdName}</b>{h._queued && <Badge tone="amber" className="ml-2">Queued</Badge>}</span>
                  {expanded ? <ChevronDown size={16} /> : <ChevronRight size={16} />}
                </button>
                <button onClick={() => {
                  setEditHh({ serverId: h.serverId, _queued: h._queued, _outboxId: h._outboxId })
                  setHform({ household_name: h.householdName || '', is_4ps: !!h.is4ps })
                  hhModal.openModal()
                }} className="ml-2 rounded-md p-1.5 text-bodytext hover:bg-slate-100 hover:text-primary" aria-label={`Edit ${h.householdName}`}>
                  <Pencil size={15} />
                </button>
                <button onClick={() => setDelHh({ family: h })} className="ml-1 rounded-md p-1.5 text-bodytext hover:bg-lighterror hover:text-error" aria-label={`Delete ${h.householdName}`} title="Delete family">
                  <Trash2 size={15} />
                </button>
              </div>
              {expanded && (
                <div className="border-t border-ld px-4 py-3">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <p className="text-xs text-bodytext">Family members: <b className="text-slate-800">{hhMembers(hKey).length}</b></p>
                    <Button size="sm" variant="outline" onClick={() => openMemCreate(h)}><Plus size={14} /> Family Member</Button>
                  </div>
                  <ul className="mt-2 divide-y divide-slate-100 text-sm">
                    {hhMembers(hKey).map((x) => {
                      const ets = eligibleTypes(x)
                      const xKey = rowKey(x)
                      return (
                      <li key={xKey} className="flex items-center justify-between gap-2 py-1.5">
                        <span className="text-slate-700">
                          {x.firstName} {x.lastName}
                          {x._queued && <Badge tone="amber" className="ml-1.5">Queued</Badge>}
                          {x.isHead && <Badge tone="teal" className="ml-1.5">Head</Badge>}
                          <span className="text-bodytext"> · {formatDate(x.birthDate)} ({formatAge(x.birthDate)}) · {x.sex}</span>
                          <EligBadges
                            mem={x}
                            counts={svcCounts(hKey, xKey)}
                            onPick={(t) => openRecords({ ...x, _ref: xKey, householdServerId: hKey }, t)}
                          />
                        </span>
                        <span className="flex shrink-0 gap-1">
                          <button onClick={() => {
                            setEditMember({ serverId: x.serverId, _queued: x._queued, _outboxId: x._outboxId })
                            setMform({
                              first_name: x.firstName || '', middle_name: x.middleName || '', last_name: x.lastName || '',
                              birth_date: (x.birthDate || '').slice(0, 10), sex: x.sex || 'Female',
                              relationship: x.relationship || '', civil_status: x.civilStatus || 'Single',
                              philhealthId: x.philhealthId || '', philhealth_id: x.philhealthId || '',
                            })
                            memModal.openModal()
                          }} className="rounded-md p-1.5 text-bodytext hover:bg-slate-100 hover:text-primary" aria-label={`Edit ${x.firstName}`}>
                            <Pencil size={15} />
                          </button>
                          <button
                            onClick={() => openSurvey({ ...x, _ref: xKey, _hhKey: hKey })}
                            disabled={ets.length === 0}
                            title={ets.length === 0 ? 'No eligible surveys for this family member' : 'Add survey'}
                            className="rounded-md border border-ld px-2 py-1 text-xs hover:border-primary hover:text-primary disabled:cursor-not-allowed disabled:opacity-40"
                          >
                            Survey
                          </button>
                          <button
                            onClick={() => setDelMember({ member: x })}
                            title={`Delete ${x.firstName} ${x.lastName}`}
                            aria-label={`Delete family member ${x.firstName} ${x.lastName}`}
                            className="rounded-md p-1.5 text-bodytext hover:bg-lighterror hover:text-error"
                          >
                            <Trash2 size={15} />
                          </button>
                        </span>
                      </li>
                      )
                    })}
                    {hhMembers(hKey).length === 0 && <li className="py-2 text-xs text-bodytext">No family members yet — add the first one above.</li>}
                  </ul>
                </div>
              )}
            </div>
            )
          })}
        </Card>
      ))}

      {/* Household create/edit */}
      <Modal open={famModal.open} onClose={() => { famModal.close(); setEditFam(null) }} title={editFam ? `Edit Household — ${editFam.family_name}` : 'New Household'} actions={<Button onClick={() => saveFamily.mutate()} disabled={saveFamily.isPending}>{saveFamily.isPending ? <><Spinner className="text-white" /> Saving…</> : 'Save'}</Button>}>
        <div className="space-y-3">
          {lockedToOwn && <p className="rounded-lg bg-lightprimary px-3 py-2 text-xs text-primary">Barangay and purok follow your BHW assignment.</p>}
          <div className="grid grid-cols-2 gap-3">
            <Field label="Household Name"><input className={inputCls} value={famForm.family_name} onChange={(e) => setFamForm({ ...famForm, family_name: e.target.value })} /></Field>
            <Field label="Household No. (manual)"><input className={inputCls} value={famForm.household_no} onChange={(e) => setFamForm({ ...famForm, household_no: e.target.value })} /></Field>
          </div>
          <div className="grid grid-cols-2 gap-3">
            <Field label="Purok">
              {lockedToOwn
                ? <p className="rounded-lg bg-slate-50 px-3 py-2 text-sm font-medium text-slate-800">{famForm.purok || (ownBarangays[0]?.pivot?.purok || '—')}</p>
                : <input className={inputCls} value={famForm.purok} onChange={(e) => setFamForm({ ...famForm, purok: e.target.value })} />}
            </Field>
            <Field label="Calendar Year"><input className={inputCls} type="number" value={famForm.calendar_year} onChange={(e) => setFamForm({ ...famForm, calendar_year: +e.target.value })} /></Field>
          </div>
          <div>
            <p className="mb-1.5 block text-sm font-semibold text-slate-700">Environmental Sanitation</p>
            <div className="grid gap-2 sm:grid-cols-2">
              {SANITATION_FIELDS.map(({ slug, label }) => {
                const checked = (famForm.sanitation || []).includes(slug)
                return (
                  <label
                    key={slug}
                    className={`flex cursor-pointer items-center justify-between gap-2 rounded-lg border px-3 py-2 text-sm ${checked ? 'border-primary bg-lightprimary text-primary' : 'border-ld text-slate-700'}`}
                  >
                    <span className="flex items-center gap-2">
                      <input
                        type="checkbox"
                        checked={checked}
                        onChange={() => setFamForm((f) => {
                          const current = f.sanitation || []
                          return {
                            ...f,
                            sanitation: current.includes(slug)
                              ? current.filter((x) => x !== slug)
                              : [...current, slug],
                          }
                        })}
                        className="h-4 w-4 accent-teal-700"
                      />
                      {label}
                    </span>
                    <span className={`text-xs font-medium ${checked ? 'text-primary' : 'text-bodytext'}`}>{checked ? 'With' : 'Without'}</span>
                  </label>
                )
              })}
            </div>
          </div>
          <div className="grid grid-cols-2 gap-3">
            <Field label="Water source">
              <select className={inputCls} value={famForm.water_source_id} onChange={(e) => setFamForm({ ...famForm, water_source_id: e.target.value })}>
                <option value="">Not recorded</option>
                {(waterSources || []).map((w) => <option key={w.id} value={w.id}>{w.code} - {w.label}</option>)}
              </select>
            </Field>
            <Field label="Barangay">
              {!lockedToOwn
                ? <select className={inputCls} value={famForm.barangay_id} onChange={(e) => setFamForm({ ...famForm, barangay_id: e.target.value })}><option value="">Select…</option>{(barangays || []).map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</select>
                : <p className="rounded-lg bg-slate-50 px-3 py-2 text-sm font-medium text-slate-800">{(ownBarangays.find((b) => String(b.id) === String(famForm.barangay_id)) || ownBarangays[0] || {}).name || '—'}</p>}
            </Field>
          </div>
        </div>
      </Modal>

      {/* Family create/edit */}
      <Modal open={hhModal.open} onClose={() => { hhModal.close(); setEditHh(null); setTargetFamily(null) }} title={editHh ? 'Edit Family' : `New Family — ${targetFamily?.family_name || ''}`} actions={<Button onClick={() => saveHousehold.mutate()} disabled={saveHousehold.isPending}>{saveHousehold.isPending ? <><Spinner className="text-white" /> Saving…</> : 'Save'}</Button>}>
        <div className="space-y-3">
          <Field label="Family name"><input className={inputCls} value={hform.household_name} onChange={(e) => setHform({ ...hform, household_name: e.target.value })} /></Field>
          <Field label="4Ps beneficiary">
            <select className={inputCls} value={hform.is_4ps ? '1' : '0'} onChange={(e) => setHform({ ...hform, is_4ps: e.target.value === '1' })}>
              <option value="0">No</option><option value="1">Yes</option>
            </select>
          </Field>
        </div>
      </Modal>

      {/* Family member create/edit */}
      <Modal open={memModal.open} onClose={() => { memModal.close(); setEditMember(null); setTargetHousehold(null) }} title={editMember ? 'Edit Family Member' : 'New Family Member'} actions={<Button onClick={() => saveMember.mutate()} disabled={saveMember.isPending}>{saveMember.isPending ? <><Spinner className="text-white" /> Saving…</> : 'Save'}</Button>}>
        <div className="space-y-3">
          <div className="grid grid-cols-3 gap-3">
            <Field label="First name"><input className={inputCls} value={mform.first_name} onChange={(e) => setMform({ ...mform, first_name: e.target.value })} /></Field>
            <Field label="Middle name"><input className={inputCls} value={mform.middle_name} onChange={(e) => setMform({ ...mform, middle_name: e.target.value })} /></Field>
            <Field label="Last name"><input className={inputCls} value={mform.last_name} onChange={(e) => setMform({ ...mform, last_name: e.target.value })} /></Field>
          </div>
          <div className="grid grid-cols-2 gap-3">
            <div>
              <Field label="Birth date"><input className={inputCls} type="date" value={mform.birth_date} onChange={(e) => setMform({ ...mform, birth_date: e.target.value })} /></Field>
              {mform.birth_date && <p className="mt-1 text-xs text-bodytext">Age: {formatAge(mform.birth_date)}</p>}
            </div>
            <Field label="Sex">
              <select className={inputCls} value={mform.sex} onChange={(e) => setMform({ ...mform, sex: e.target.value })}>
                <option>Female</option><option>Male</option>
              </select>
            </Field>
          </div>
          <div className="grid grid-cols-2 gap-3">
            <RelationshipField value={mform.relationship} onChange={(v) => setMform({ ...mform, relationship: v })} />
            <Field label="Civil status">
              <select className={inputCls} value={mform.civil_status} onChange={(e) => setMform({ ...mform, civil_status: e.target.value })}>
                <option>Single</option><option>Married</option><option>Widowed</option><option>Separated</option><option>Live-in</option>
              </select>
            </Field>
          </div>
          <Field label="PhilHealth ID (optional)"><input className={inputCls} value={mform.philhealth_id} onChange={(e) => setMform({ ...mform, philhealth_id: e.target.value })} /></Field>
        </div>
      </Modal>

      {/* Per-member survey */}
      <Modal open={surveyModal.open} onClose={() => { surveyModal.close(); setSurveyMember(null); setEditSurvey(null) }} title={`${editSurvey ? 'Edit survey' : 'Survey'} — ${surveyMember ? `${surveyMember.firstName} ${surveyMember.lastName}` : ''}`} actions={<Button onClick={() => saveSurvey.mutate()} disabled={saveSurvey.isPending || !surveyMember || !surveyElig.ok}>{saveSurvey.isPending ? <><Spinner className="text-white" /> Saving…</> : editSurvey ? 'Update survey' : 'Save survey'}</Button>}>
        <div className="space-y-3">
          {!surveyElig.ok && surveyMember && (
            <p className="rounded-lg bg-lightwarning p-3 text-sm text-amber-800">Not eligible: {surveyElig.reason}</p>
          )}
          <div className="flex gap-2">
            {SURVEY_TYPES.map((t) => {
              const e = surveyMember ? eligibility(surveyMember) : { ok: true, reason: '' }
              const active = surveyType === t.value
              return (
                <button
                  key={t.value}
                  disabled={!e.ok}
                  title={e.ok ? t.label : `${t.label} — ${e.reason}`}
                  onClick={() => setSurveyType(t.value)}
                  className={`flex items-center gap-1.5 rounded-md px-3 py-1.5 text-xs font-medium ${active
                    ? 'bg-lightprimary text-primary'
                    : e.ok ? 'border border-ld text-bodytext hover:text-primary' : 'cursor-not-allowed border border-ld text-slate-300'}`}
                >
                  <t.icon size={14} /> {t.label}
                </button>
              )
            })}
          </div>
          {surveyType === 'family_planning' && (
            <>
              <div className="grid grid-cols-3 gap-3">
                <Field label="Calendar year"><input className={inputCls} type="number" value={sform.calendar_year} onChange={(e) => setSform({ ...sform, calendar_year: +e.target.value })} /></Field>
                <Field label="Status">
                  <select className={inputCls} value={sform.status} onChange={(e) => setSform({ ...sform, status: e.target.value })}>
                    <option>User</option><option>Non-user</option>
                  </select>
                </Field>
                <Field label="Pregnant">
                  <select className={inputCls} value={sform.is_pregnant ? '1' : '0'} onChange={(e) => setSform({ ...sform, is_pregnant: e.target.value === '1' })}>
                    <option value="0">No</option><option value="1">Yes</option>
                  </select>
                </Field>
              </div>
              <div className="grid grid-cols-2 gap-3">
                {sform.status === 'User' && (
                  <Field label="Method used">
                    <select className={inputCls} value={sform.method_used} onChange={(e) => setSform({ ...sform, method_used: e.target.value })}>
                      <option value="">Select…</option>
                      {['Pills', 'Condom', 'IUD', 'Injectable', 'Implant', 'LAM', 'BTL', 'Vasectomy', 'NFP'].map((t) => <option key={t}>{t}</option>)}
                    </select>
                  </Field>
                )}
                <Field label="Partner (same family)">
                  <select className={inputCls} value={sform.partner_member_id} onChange={(e) => setSform({ ...sform, partner_member_id: e.target.value })}>
                    <option value="">None</option>
                    {(memByHh.get(surveyMember?.householdServerId) || []).filter((x) => rowKey(x) !== (surveyMember._ref ?? surveyMember.serverId)).map((x) => (
                      <option key={rowKey(x)} value={rowKey(x)}>{x.firstName} {x.lastName}{x._queued ? ' (queued)' : ''}</option>
                    ))}
                  </select>
                </Field>
              </div>
              <div className="grid grid-cols-3 gap-3">
                <Field label="Occupation"><input className={inputCls} value={sform.occupation} onChange={(e) => setSform({ ...sform, occupation: e.target.value })} /></Field>
                <Field label="Education"><input className={inputCls} value={sform.education} onChange={(e) => setSform({ ...sform, education: e.target.value })} /></Field>
                <Field label="Children"><input className={inputCls} type="number" min="0" value={sform.number_of_children} onChange={(e) => setSform({ ...sform, number_of_children: e.target.value })} /></Field>
              </div>
              <Field label="Monthly income"><input className={inputCls} type="number" min="0" step="0.01" value={sform.monthly_income} onChange={(e) => setSform({ ...sform, monthly_income: e.target.value })} /></Field>
            </>
          )}
        </div>
      </Modal>

      {/* Existing records for one member + survey type */}
      <Modal open={recModal.open} onClose={() => { recModal.close(); setRecView(null) }} title={recView ? `${recView.type === 'vitamin_a' ? 'Vitamin A' : recView.type === 'family_planning' ? 'Family Planning' : 'Deworming'} — ${recView.member.firstName} ${recView.member.lastName}` : 'Records'}>
        {!recView ? <p className="text-sm text-bodytext">Loading…</p> : <MemberRecords member={recView.member} type={recView.type} hhSvc={hhSvc} outbox={outbox} cached={{ deworming: cacheDew, vitamin_a: cacheVit, family_planning: cacheFp }} />}
      </Modal>

      {/* Clear all on-device data */}
      <Modal
        open={clearModal.open} onClose={() => clearModal.close()} title="Clear data on this device?"
        actions={<>
          <Button variant="outline" onClick={() => clearModal.close()}>Cancel</Button>
          <Button
            variant="danger" disabled={clearing}
            onClick={async () => {
              setClearing(true)
              try {
                await clearDeviceData()
                qc.invalidateQueries({ queryKey: ['outbox-pending'] })
                qc.invalidateQueries({ queryKey: ['local-families'] })
                qc.invalidateQueries({ queryKey: ['cache-families'] })
                qc.invalidateQueries({ queryKey: ['cache-households'] })
                qc.invalidateQueries({ queryKey: ['cache-members'] })
                qc.invalidateQueries({ queryKey: ['cache-service'] })
                setLastPreload(null)
                clearModal.close()
                toast.success('On-device data cleared. Your login and server records are untouched.')
              } catch {
                toast.error('Could not clear device data.')
              } finally {
                setClearing(false)
              }
            }}
          >
            {clearing ? <><Spinner className="text-white" /> Clearing…</> : 'Delete everything on this device'}
          </Button>
        </>}
      >
        <p className="text-sm text-slate-700">
          This permanently deletes <b>queued (unsynced) records</b> and the <b>downloaded offline copy</b> on this device.
          Anything already synced stays safe on the server, and you stay logged in.
        </p>
      </Modal>

      <Modal
        open={!!headFam} onClose={() => !setFamilyHead.isPending && setHeadFam(null)}
        title="Select household head"
        actions={<>
          <Button variant="outline" onClick={() => setHeadFam(null)} disabled={setFamilyHead.isPending}>Cancel</Button>
          <Button disabled={!headPick || setFamilyHead.isPending} onClick={saveHead}>
            {setFamilyHead.isPending ? <><Spinner className="text-white" /> Saving…</> : 'Set as head'}
          </Button>
        </>}
      >
        <p className="text-sm text-slate-700">
          Choose one family member to be the household head of <b>{headFam?.family_name}</b>.
        </p>
        {(() => {
          const members = headFam ? famMembers(rowKey(headFam)) : []
          if (!members.length) {
            return <p className="mt-3 rounded-lg border border-dashed border-ld p-4 text-center text-sm text-bodytext">Add a family member first before selecting a household head.</p>
          }
          return (
            <div className="mt-3 max-h-72 space-y-1 overflow-auto">
              {members.map((m) => {
                const key = rowKey(m)
                const chosen = headPick === key
                return (
                  <button
                    key={key} type="button" onClick={() => setHeadPick(key)}
                    className={`flex w-full items-center justify-between gap-2 rounded-lg border px-3 py-2 text-left text-sm ${chosen ? 'border-primary bg-primary/5' : 'border-ld hover:bg-slate-50'}`}
                  >
                    <span className="text-slate-700">
                      <b>{m.firstName} {m.lastName}</b>
                      <span className="text-bodytext"> · {m.relationship}</span>
                      {m._queued && <Badge tone="amber" className="ml-1.5">Queued</Badge>}
                    </span>
                    {chosen && <Badge tone="teal">Head</Badge>}
                  </button>
                )
              })}
            </div>
          )
        })()}
      </Modal>

      {/* Delete one household's local records */}
      <Modal
        open={!!delFam} onClose={() => !deletingFam && setDelFam(null)}
        title={delFam?._queued ? `Discard unsynced household?` : `Delete downloaded copy?`}
        actions={<>
          <Button variant="outline" onClick={() => setDelFam(null)} disabled={deletingFam}>Cancel</Button>
          <Button variant="danger" disabled={deletingFam} onClick={() => deleteLocalFamily()}>
            {deletingFam ? <><Spinner className="text-white" /> Deleting…</> : 'Delete'}
          </Button>
        </>}
      >
        <p className="text-sm text-slate-700">
          {delFam?._queued ? (
            <><b>{delFam?.family_name}</b> was never sent to the server — discarding loses it permanently.</>
          ) : (
            <><b>{delFam?.family_name}</b> and its downloaded families, family members, and surveys will be removed from this device. Server records stay untouched, and queued changes for this household are kept.</>
          )}
        </p>
      </Modal>

      <Modal
        open={!!delHh} onClose={() => !deletingHh && setDelHh(null)}
        title={delHh?.family?._queued ? 'Discard unsynced family?' : 'Delete family?'}
        actions={<>
          <Button variant="outline" onClick={() => setDelHh(null)} disabled={deletingHh}>Cancel</Button>
          <Button variant="danger" disabled={deletingHh} onClick={() => deleteNestedFamily()}>
            {deletingHh ? <><Spinner className="text-white" /> Deleting…</> : 'Delete family'}
          </Button>
        </>}
      >
        <p className="text-sm text-slate-700">
          <b>{delHh?.family?.householdName}</b> and its family members and surveys will be removed from this household.
          {delHh?.family?._queued
            ? ' This family was never sent to the server — deleting loses it permanently.'
            : ' The deletion is saved on this device and syncs when online. If the family is already official, the server may refuse.'}
        </p>
      </Modal>

      <Modal
        open={!!delMember} onClose={() => !deletingMember && setDelMember(null)}
        title="Delete family member?"
        actions={<>
          <Button variant="outline" onClick={() => setDelMember(null)} disabled={deletingMember}>Cancel</Button>
          <Button variant="danger" disabled={deletingMember} onClick={() => deleteFamilyMember()}>
            {deletingMember ? <><Spinner className="text-white" /> Deleting…</> : 'Delete family member'}
          </Button>
        </>}
      >
        <p className="text-sm text-slate-700">
          <b>{delMember?.member?.firstName} {delMember?.member?.lastName}</b> will be removed from this family.
          {delMember?.member?._queued
            ? ' This family member was never sent to the server — deleting loses it permanently.'
            : ' The deletion is saved on this device and syncs when online. If the family member is already official, the server may refuse.'}
        </p>
      </Modal>

      <Modal
        open={!!delSurvey} onClose={() => !deletingSurvey && setDelSurvey(null)}
        title="Delete survey?"
        actions={<>
          <Button variant="outline" onClick={() => setDelSurvey(null)} disabled={deletingSurvey}>Cancel</Button>
          <Button variant="danger" disabled={deletingSurvey} onClick={() => confirmDeleteSurvey()}>
            {deletingSurvey ? <><Spinner className="text-white" /> Deleting…</> : 'Delete survey'}
          </Button>
        </>}
      >
        <p className="text-sm text-slate-700">
          <b>{delSurvey?.member ? `${delSurvey.member.firstName} ${delSurvey.member.lastName}` : ''}</b>
          &rsquo;s Family Planning survey{delSurvey?.record?.calendar_year ? ` for ${delSurvey.record.calendar_year}` : ''} will be removed on this device and deleted on the server once synced.
          Only surveys the PHN has not received yet can be deleted.
        </p>
      </Modal>
    </div>
  )

  function MemberRecords({ member, type, hhSvc, outbox, cached }) {
    // member._ref is the stable key: numeric server id once synced, q:<id> temp ref while queued.
    const mRef = member._ref ?? member.serverId
    const pending = (outbox || []).filter((o) => o.synced === SYNC.PENDING)
    // A delete queued on this device hides the row immediately, even before
    // the server has seen the request.
    const deleted = new Set(
      pending
        .filter((o) => o.op === 'delete' && ENTITY_TO_TYPE[o.entity] === type)
        .map((o) => o.payload?.serverId),
    )
    // Unsynced corrections overlay the stored row so an edit is visible
    // immediately, exactly like a queued create.
    const updates = new Map(
      pending
        .filter((o) => o.op === 'update' && ENTITY_TO_TYPE[o.entity] === type && o.payload?.serverId != null)
        .map((o) => [o.payload.serverId, o.payload]),
    )
    const withPending = (row) => {
      const patch = updates.get(row._serverId ?? row.serverId ?? row.id)
      return patch ? { ...row, ...patch } : row
    }
    const serverIds = new Set()
    const server = ((hhSvc[member.householdServerId] || {})[type] || [])
      .filter((d) => d.member_id === member.serverId && !deleted.has(d.id))
      .map((d) => {
        serverIds.add(d.id)
        return withPending({ ...d, _serverId: d.id, _source: d.official ? 'Official' : 'Synced' })
      })
    const local = (cached[type] || [])
      .filter((d) => d.memberServerId === member.serverId && !serverIds.has(d.serverId) && !deleted.has(d.serverId))
      .map((d) => withPending({
        id: `c-${d.serverId}`, _serverId: d.serverId, member_id: d.memberServerId,
        calendar_year: d.calendarYear, status: d.status, is_pregnant: !!d.isPregnant,
        method_used: d.methodUsed, occupation: d.occupation, education: d.education,
        number_of_children: d.children, monthly_income: d.income,
        partner_member_id: d.partnerMemberId ?? '',
        official: !!d.official,
        _source: d.official ? 'Official' : 'Offline copy',
      }))
    const queued = (outbox || [])
      .filter((o) => o.synced === SYNC.PENDING && o.op === 'create' && ENTITY_TO_TYPE[o.entity] === type && o.payload?.member_id === mRef)
      .map((o) => ({ ...o.payload, id: `q-${o.id}`, _outboxId: o.id, _source: 'Queued' }))
    const rows = [...queued, ...server, ...local]
    if (rows.length === 0) {
      return <p className="rounded-lg border border-dashed border-ld p-6 text-center text-sm text-bodytext">No {type.replace('_', ' ')} records for this family member yet.</p>
    }
    return (
      <ul className="divide-y divide-slate-100">
        {rows.map((r) => {
          const locked = !!r.official
          return (
            <li key={r.id} className="flex items-center justify-between gap-2 py-2 text-sm">
              <span className="text-slate-700">
                {type === 'family_planning'
                  ? <><b>{r.status}</b> · {r.calendar_year}{r.method_used ? ` · ${r.method_used}` : ''}{r.is_pregnant ? ' · Pregnant' : ''}</>
                  : <><b>{formatDate(r.date_given)}</b>{r.deworming_type ? ` · ${r.deworming_type}` : ''}{r.quantity ? ` · ${r.quantity}` : ''}</>}
                {r.remarks ? <span className="text-bodytext"> · {r.remarks}</span> : null}
              </span>
              <span className="flex shrink-0 items-center gap-1">
                <Badge tone={locked ? 'green' : r._source === 'Queued' ? 'amber' : r._source === 'Offline copy' ? 'blue' : 'green'}>
                  {locked ? 'Official' : r._source}
                </Badge>
                {!locked && (
                  <>
                    <button
                      onClick={() => startEditSurvey(member, r, type)}
                      title="Edit survey"
                      aria-label="Edit survey"
                      className="rounded-md p-1.5 text-bodytext hover:bg-slate-100 hover:text-primary"
                    >
                      <Pencil size={15} />
                    </button>
                    <button
                      onClick={() => setDelSurvey({ record: r, member, type })}
                      title="Delete survey"
                      aria-label="Delete survey"
                      className="rounded-md p-1.5 text-bodytext hover:bg-lighterror hover:text-error"
                    >
                      <Trash2 size={15} />
                    </button>
                  </>
                )}
              </span>
            </li>
          )
        })}
      </ul>
    )
  }

  function refreshCaches() {
    qc.invalidateQueries({ queryKey: ['cache-families'] })
    qc.invalidateQueries({ queryKey: ['cache-households'] })
    qc.invalidateQueries({ queryKey: ['cache-members'] })
    qc.invalidateQueries({ queryKey: ['cache-service'] })
  }
}
