import api from './api'
import { db, setLastSync, SYNC, pendingCreates } from './db'

// Sync queued create/update ops when connectivity returns (§12).
// - Creates push first (insertion order), updates follow by server id.
// - 409 (record locked by a PHN-received submission), 422 (validation) and
//   403 (policy refusal — e.g. collection_closed on a service type the BHW
//   may no longer collect) are TERMINAL: the same payload would fail again,
//   so the row leaves the retry loop and waits for the worker to retry or
//   discard it. Rows that merely hit a network error stay PENDING and are
//   retried on the next run.
// - Successfully synced rows are DELETED from local storage; failures stay
//   visible with their error until resolved.
const BASE = {
  // Household is the top-level collection record; Family is its child. The
  // local entity names predate the swap and are kept so queued rows from
  // older devices still resolve; only the endpoint each entity pushes to
  // changed.
  family: '/households', household: '/families', member: '/members',
  deworming: '/deworming', vitaminA: '/deworming', familyPlanning: '/deworming',
}
const TYPE = { deworming: 'deworming', vitaminA: 'vitamin_a', familyPlanning: 'family_planning' }

// Entities that have an annual "copy" in the next calendar year. Household
// collection is yearly, so an edit to a locked record belongs on the new year's
// copy. Service records (deworming / vitamin A / family planning) are NOT
// forked — they are new rows per round or per year and must be created fresh.
const FORKABLE = new Set(['family', 'household', 'member'])
// The endpoint/fork vocabulary names the real model (household = top level,
// family = child); the local entity names are the swapped legacy pair.
const FORK_TYPE = { family: 'household', household: 'family', member: 'member' }
const LOCAL_TABLE = { family: 'families', household: 'households', member: 'members' }

function pushed(item) {
  window.dispatchEvent(new CustomEvent('healthlink:sync-done', { detail: { id: item.id } }))
}

// Reference fields that may hold a temporary queued-parent ref ("q:<outboxId>").
const REF_KEYS = ['family_id', 'household_id', 'member_id', 'partner_member_id']

async function readIdMap() {
  return (await db.meta.get('idmap'))?.value || {}
}

// Rewrite q:N temp refs to real server ids synced earlier in this (or a past) run.
// Throws when the parent hasn't synced yet so the item stays queued with a
// clear message instead of failing server validation opaquely.
export async function resolveTempRefs(payload) {
  const map = await readIdMap()
  const out = { ...payload }
  for (const k of REF_KEYS) {
    const v = out[k]
    if (typeof v !== 'string') continue
    const m = /^q:(\d+)$/.exec(v)
    if (!m) continue
    if (map[m[1]] == null) throw new Error(`waiting for parent record to sync (${k})`)
    out[k] = map[m[1]]
  }
  return out
}

async function rememberId(outboxId, serverId) {
  const map = await readIdMap()
  map[outboxId] = serverId
  await db.meta.put({ key: 'idmap', value: map })
}

// Rows queued before the household/family swap used the old names. Translate
// them onto the current endpoint vocabulary so a device that went offline
// mid-upgrade still syncs instead of failing validation.
function normalizePayload(entity, payload) {
  const p = { ...payload }
  if (entity === 'family') {
    // top-level Household
    p.household_name = p.household_name ?? p.family_name
  } else if (entity === 'household') {
    // child Family
    p.family_name = p.family_name ?? p.household_name
    p.household_id = p.household_id ?? p.family_id
  } else if (entity === 'member') {
    p.family_id = p.family_id ?? p.household_id
  }
  return p
}

async function processItem(item) {
  const base = BASE[item.entity]
  if (!base) throw new Error('unknown entity ' + item.entity)
  const params = TYPE[item.entity] ? { type: TYPE[item.entity] } : undefined
  if (item.op === 'create') {
    const payload = await resolveTempRefs(normalizePayload(item.entity, item.payload))
    const res = await api.post(base, payload, { params })
    const rec = res.data?.data
    if (rec?.id != null) await rememberId(item.id, rec.id)
    return rec || null
  } else if (item.op === 'delete') {
    const id = item.payload?.serverId ?? item.payload?.id
    if (!id) throw new Error('delete without server id')
    await api.delete(`${base}/${id}`, { params })
    return null
  } else if (item.op === 'update') {
    // Strip client-only keys; backend validates the rest. `type` travels as a query param.
    // eslint-disable-next-line no-unused-vars
    const { serverId, id: payloadId, member_label, type, ...changes } = normalizePayload(item.entity, item.payload)
    const id = serverId || payloadId
    if (!id) throw new Error('update without server id')
    try {
      await api.put(`${base}/${id}`, changes, { params })
    } catch (e) {
      if (!isLocked(e) || !FORKABLE.has(item.entity)) throw e
      // The record was received by the PHN, so it is immutable. Rather than
      // stranding the edit, carry it onto the next calendar year's copy and
      // replay it there — that is how yearly household collection actually works.
      const forked = await forkIntoNextYear(FORK_TYPE[item.entity], id)
      await api.put(`${base}/${forked.record_id}`, changes, { params })
      await repointLocalRecord(item.entity, id, forked)
      await db.outbox.update(item.id, { payload: { ...item.payload, serverId: forked.record_id } })
      return { forked: true, calendar_year: forked.calendar_year }
    }
    return null
  }
  return null
}

function isLocked(e) {
  return e.response?.status === 409 && e.response?.data?.code === 'locked'
}

async function forkIntoNextYear(recordType, recordId) {
  const res = await api.post('/fork', { record_type: recordType, record_id: recordId })
  const rec = res.data?.data
  if (!rec?.record_id) throw new Error('Fork did not return a record id')
  return rec
}

// The device still points at the locked record after a fork, so the cached row
// and the household/member rows hanging off it must be re-pointed at the new
// year's copy. Without this the UI keeps showing the old record and the next
// sync forks again.
async function repointLocalRecord(entity, oldId, forked) {
  const table = db[LOCAL_TABLE[entity]]
  if (!table) return
  const row = await table.where('serverId').equals(oldId).first()
  if (!row) return
  const patch = { serverId: forked.record_id, calendarYear: forked.calendar_year }
  if (entity === 'household') patch.familyServerId = forked.parent_id
  if (entity === 'member') patch.householdServerId = forked.parent_id
  await table.update(row.id, patch)
}

// Sync one outbox row by id. Returns { ok: true, created } or { ok: false }.
export async function syncOne(id) {
  const item = await db.outbox.get(id)
  if (!item || item.synced !== SYNC.PENDING) return { ok: true, skipped: true }
  try {
    const created = await processItem(item)
    await db.outbox.delete(item.id)
    await setLastSync(new Date().toISOString())
    pushed(item)
    return { ok: true, created }
  } catch (e) {
    const status = e.response?.status
    const message = e.response?.data?.message || e.message
    // Terminal rejections leave the retry loop; transient errors stay pending.
    // 403 is terminal too: a policy refusal (collection_closed) cannot heal on
    // retry — the same reasoning that makes 422 terminal.
    const terminal = status === 422 || status === 403 ? SYNC.FAILED : status === 409 ? SYNC.CONFLICT : SYNC.PENDING
    await db.outbox.update(item.id, {
      synced: terminal,
      attempts: (item.attempts || 0) + 1,
      lastError: message,
    })
    pushed(item)
    return { ok: false, message, terminal: terminal !== SYNC.PENDING }
  }
}

// Re-queue a terminal row after the worker has corrected it on the server side.
export async function retryItem(id) {
  const item = await db.outbox.get(id)
  if (!item) return { ok: false }
  await db.outbox.update(id, { synced: SYNC.PENDING, attempts: (item.attempts || 0) + 1, lastError: undefined })
  return syncOne(id)
}

// Drop a terminal row from the device. The on-device copy is untouched, so
// discarding only clears the failed queue entry.
export async function discardItem(id) {
  await db.outbox.delete(id)
  pushed({ id })
}

export async function syncOutbox(onProgress) {
  const pending = await db.outbox.where('synced').equals(SYNC.PENDING).toArray()
  let ok = 0, failed = 0, created = 0
  const errors = []
  // Report the true queue size before the first round-trip so a progress
  // overlay never shows a stale total.
  onProgress?.({ ok, failed, total: pending.length })
  for (const item of pending) {
    const r = await syncOne(item.id)
    if (r.ok && !r.skipped) { ok++; if (r.created) created++ }
    else if (!r.ok) {
      failed++
      if (r.message && errors.length < 3) errors.push(r.message)
    }
    onProgress?.({ ok, failed, total: pending.length })
  }
  if (ok > 0 || pending.length === 0) await setLastSync(new Date().toISOString())
  pushed({ id: 0 })
  return { ok, failed, created, total: pending.length, errors }
}

// Deworming and Vitamin A are semiannual, collected on their own cycle, so they
// get their own push instead of riding along with a household sync.
//
// This deliberately sends CREATE rows only. A service record is a leaf: it
// attaches to a member and never changes family, household or member data, so
// this cannot alter a household record even indirectly. Queued updates of any
// kind are left untouched in the queue.
//
// A record whose member has not reached the server yet still points at a
// temporary "q:<id>" reference. Those are held back and reported as `blocked`
// rather than pushed and failed, because the fix is "sync the household data
// first", which the BHW can actually do.
export async function syncServiceCreates(entities, onProgress) {
  const items = await pendingCreates(entities)
  let ok = 0, blocked = 0, failed = 0
  const errors = []
  onProgress?.({ ok, blocked, failed, total: items.length })

  for (const item of items) {
    const ref = item.payload?.member_id
    if (typeof ref === 'string' && ref.startsWith('q:')) {
      const map = await readIdMap()
      if (map[ref.slice(2)] == null) {
        blocked++
        if (errors.length < 3) errors.push('Some records belong to a household that has not synced yet.')
        onProgress?.({ ok, blocked, failed, total: items.length })
        continue
      }
    }
    const r = await syncOne(item.id)
    if (r.ok && !r.skipped) ok++
    else if (!r.ok) {
      failed++
      if (r.message && errors.length < 3) errors.push(r.message)
    }
    onProgress?.({ ok, blocked, failed, total: items.length })
  }

  if (ok > 0) await setLastSync(new Date().toISOString())
  pushed({ id: 0 })
  return { ok, blocked, failed, total: items.length, errors }
}
