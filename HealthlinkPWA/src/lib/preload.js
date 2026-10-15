import api from '../services/api'
import { bulkReplace, upsertRows, setMeta } from '../services/db'

const stamp = () => new Date().toISOString()

// Shape the server rows into the on-device cache rows. Kept in one place so the
// full-barangay download and the single-household download stay identical.
export const toFamilyRow = (f) => ({
  serverId: f.id, family_name: f.family_name, purok: f.purok, calendarYear: f.calendar_year,
  water_sanitation: f.water_sanitation, waterSourceId: f.water_source_id ?? null,
  barangayId: f.barangay_id, barangayName: f.barangay?.name || '',
  updatedAt: stamp(),
})
export const toHouseholdRow = (h, familyServerId) => ({
  serverId: h.id, familyServerId, householdNo: h.household_no, householdName: h.household_name,
  is4ps: !!h.is_4ps, updatedAt: stamp(),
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

// One-tap offline bundle (§12): the BHW's families with nested households
// and members, plus all three service lists. Overwrites the previous copy.
export async function downloadOfflineCopy() {
  // Bulk download gets a longer budget — rural connections are slow.
  const slow = { timeout: 120000 }
  const fams = (await api.get('/families', { params: { per_page: 1000 }, ...slow })).data.data
  const famRows = [], hhRows = [], memRows = []
  for (const f of fams) {
    famRows.push(toFamilyRow(f))
    for (const hh of (f.households || [])) {
      hhRows.push(toHouseholdRow(hh, f.id))
      for (const x of (hh.members || [])) memRows.push(toMemberRow(x, hh.id))
    }
  }
  await bulkReplace('families', famRows)
  await bulkReplace('households', hhRows)
  await bulkReplace('members', memRows)
  const svc = await serviceRows({}, slow)
  for (const t of Object.keys(SERVICE_MAPPERS)) await bulkReplace(SERVICE_TABLE[t], svc[t].map(SERVICE_MAPPERS[t]))
  const at = stamp()
  await setMeta('lastPreload', at)
  return { stamp: at, families: famRows.length, members: memRows.length }
}

// Targeted download: just one household, its family, its members and their
// service records — merged into whatever is already on the device. Used when a
// submission came back rejected and only that household needs correcting, so
// the BHW doesn't re-download a whole barangay to fix one record.
export async function downloadHouseholdCopy(householdId) {
  const slow = { timeout: 120000 }
  const hh = (await api.get(`/households/${householdId}`, slow)).data.data
  if (!hh) throw new Error('Household not found.')

  await upsertRows('families', [toFamilyRow(hh.family)])
  await upsertRows('households', [toHouseholdRow(hh, hh.family_id)])
  await upsertRows('members', (hh.members || []).map((m) => toMemberRow(m, hh.id)))

  const svc = await serviceRows({ household_id: hh.id }, slow)
  const counts = {}
  for (const t of Object.keys(SERVICE_MAPPERS)) {
    await upsertRows(SERVICE_TABLE[t], svc[t].map(SERVICE_MAPPERS[t]))
    counts[t] = svc[t].length
  }
  const at = stamp()
  await setMeta('lastPreload', at)
  return { stamp: at, household: hh, members: (hh.members || []).length, services: counts }
}
