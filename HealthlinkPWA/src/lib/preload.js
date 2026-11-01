import api from '../services/api'
import { bulkReplace, upsertRows, setMeta } from '../services/db'

const stamp = () => new Date().toISOString()

// The API's top-level collection record is now Household; Family is the
// household's child and Member hangs off a family. The on-device tables keep
// their historical names (families = top level, households = child) so the
// existing Dexie database does not need a destructive migration — the row
// shapes below are what maps one onto the other.
export const toFamilyRow = (h) => ({
  serverId: h.id, family_name: h.household_name, householdNo: h.household_no || '',
  purok: h.purok, calendarYear: h.calendar_year,
  water_sanitation: h.water_sanitation, waterSourceId: h.water_source_id ?? null,
  barangayId: h.barangay_id, barangayName: h.barangay?.name || '',
  sanitation: (h.sanitation_types || h.sanitationTypes || []).map((s) => s.slug).filter(Boolean),
  updatedAt: stamp(),
})
export const toHouseholdRow = (f, householdServerId) => ({
  serverId: f.id, familyServerId: householdServerId, householdNo: '',
  householdName: f.family_name, is4ps: !!f.is_4ps, updatedAt: stamp(),
})
export const toMemberRow = (m, householdServerId) => ({
  serverId: m.id, householdServerId, firstName: m.first_name, middleName: m.middle_name || '',
  lastName: m.last_name, birthDate: String(m.birth_date || '').slice(0, 10), sex: m.sex,
  relationship: m.relationship, civilStatus: m.civil_status, philhealthId: m.philhealth_id || '',
  isHead: !!m.is_head, updatedAt: stamp(),
})
// Deworming and Vitamin A are semiannual programmes: 1st round is the first half
// of the year, 2nd round the second. Shared by the offline mappers, the offline
// form and the online service tables so all three agree.
export const roundFromDate = (dateStr) => (String(dateStr || '').slice(5, 7) >= '07' ? 2 : 1)

export const SERVICE_MAPPERS = {
  deworming: (d) => ({
    serverId: d.id, memberServerId: d.member_id, dateGiven: String(d.date_given || '').slice(0, 10),
    dewormingType: d.deworming_type, quantity: d.quantity, remarks: d.remarks || '', calendarYear: d.calendar_year,
    round: d.round || roundFromDate(d.date_given),
    updatedAt: stamp(),
  }),
  vitamin_a: (d) => ({
    serverId: d.id, memberServerId: d.member_id, dateGiven: String(d.date_given || '').slice(0, 10),
    quantity: d.quantity, remarks: d.remarks || '', calendarYear: d.calendar_year,
    round: d.round || roundFromDate(d.date_given),
    updatedAt: stamp(),
  }),
  family_planning: (d) => ({
    serverId: d.id, memberServerId: d.member_id, calendarYear: d.calendar_year, status: d.status,
    isPregnant: !!d.is_pregnant, methodUsed: d.method_used || '', occupation: d.occupation || '',
    education: d.education || '', children: d.number_of_children || 0, income: d.monthly_income ?? null,
    partnerMemberId: d.partner_member_id ?? null,
    official: !!d.official,
    updatedAt: stamp(),
  }),
}
const SERVICE_TABLE = { deworming: 'deworming', vitamin_a: 'vitaminA', family_planning: 'familyPlanning' }

const serviceRows = async (params, slow) => {
  const [dew, vit, fp] = await Promise.all([
    api.get('/deworming', { params: { type: 'deworming', per_page: 1000, ...params }, ...slow }).then((r) => r.data.data),
    api.get('/deworming', { params: { type: 'vitamin_a', per_page: 1000, ...params }, ...slow }).then((r) => r.data.data),
    api.get('/deworming', { params: { type: 'family_planning', per_page: 1000, ...params }, ...slow }).then((r) => r.data.data),
  ])
  return { deworming: dew, vitamin_a: vit, family_planning: fp }
}

// One-tap offline bundle (§12): the BHW's households with nested families
// and members, plus all three service lists. Overwrites the previous copy.
export async function downloadOfflineCopy() {
  // Bulk download gets a longer budget — rural connections are slow.
  const slow = { timeout: 120000 }
  const households = (await api.get('/households', { params: { per_page: 1000 }, ...slow })).data.data
  const famRows = [], hhRows = [], memRows = []
  for (const h of households) {
    famRows.push(toFamilyRow(h))
    for (const f of (h.families || [])) {
      hhRows.push(toHouseholdRow(f, h.id))
      for (const x of (f.members || [])) memRows.push(toMemberRow(x, f.id))
    }
  }
  await bulkReplace('families', famRows)
  await bulkReplace('households', hhRows)
  await bulkReplace('members', memRows)
  const svc = await serviceRows({}, slow)
  for (const t of Object.keys(SERVICE_MAPPERS)) await bulkReplace(SERVICE_TABLE[t], svc[t].map(SERVICE_MAPPERS[t]))
  const at = stamp()
  await setMeta('lastPreload', at)
  return { stamp: at, households: famRows.length, members: memRows.length }
}

// Targeted download: just one household, its families, members and their
// service records — merged into whatever is already on the device. Used when a
// submission came back rejected and only that household needs correcting, so
// the BHW doesn't re-download a whole barangay to fix one record.
export async function downloadHouseholdCopy(householdId) {
  const slow = { timeout: 120000 }
  const hh = (await api.get(`/households/${householdId}`, slow)).data.data
  if (!hh) throw new Error('Household not found.')

  await upsertRows('families', [toFamilyRow(hh)])
  const families = hh.families || []
  await upsertRows('households', families.map((f) => toHouseholdRow(f, hh.id)))
  await upsertRows('members', families.flatMap((f) => (f.members || []).map((m) => toMemberRow(m, f.id))))

  const svc = await serviceRows({ household_id: hh.id }, slow)
  const counts = {}
  for (const t of Object.keys(SERVICE_MAPPERS)) {
    await upsertRows(SERVICE_TABLE[t], svc[t].map(SERVICE_MAPPERS[t]))
    counts[t] = svc[t].length
  }
  const at = stamp()
  await setMeta('lastPreload', at)
  return { stamp: at, household: hh, members: families.reduce((n, f) => n + (f.members || []).length, 0), services: counts }
}
