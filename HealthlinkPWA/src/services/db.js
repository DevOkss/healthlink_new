import Dexie from 'dexie'

// Outbox row state. PENDING is retried automatically; FAILED and CONFLICT are
// terminal — the server will keep rejecting them, so they stop the retry loop
// and wait for the worker to retry or discard explicitly. Successful rows are
// deleted outright, never marked.
export const SYNC = { PENDING: 0, FAILED: 2, CONFLICT: 3 }
const NEEDS_ATTENTION = [SYNC.FAILED, SYNC.CONFLICT]

// Offline-first store for BHW workflows (§12). Purok is free-text per client decision.
export const db = new Dexie('healthlink')

db.version(1).stores({
  families: '++id, serverId, purok, calendarYear, updatedAt',
  households: '++id, serverId, familyServerId, householdNo, updatedAt',
  members: '++id, serverId, householdServerId, lastName, birthDate, updatedAt',
  deworming: '++id, serverId, memberServerId, dateGiven, updatedAt',
  vitaminA: '++id, serverId, memberServerId, dateGiven, updatedAt',
  familyPlanning: '++id, serverId, memberServerId, calendarYear, updatedAt',
  outbox: '++id, createdAt, entity, op, synced',
  meta: 'key',
})

// Let the sync badge refresh immediately after any local queue change instead
// of waiting for its polling interval.
const notifyOutboxChanged = () => {
  if (typeof window !== 'undefined') window.dispatchEvent(new CustomEvent('healthlink:outbox-changed'))
}
db.outbox.hook('creating', notifyOutboxChanged)
db.outbox.hook('updating', notifyOutboxChanged)
db.outbox.hook('deleting', notifyOutboxChanged)

export async function queueOp(entity, op, payload) {
  return db.outbox.add({ entity, op, payload, createdAt: new Date().toISOString(), synced: SYNC.PENDING, attempts: 0 })
}

// Coalescing update queue: repeated edits of the same record merge into ONE
// pending row (latest wins) instead of stacking a row per keystroke/change,
// so the sync count can't inflate while tapping through options.
// Requires a serverId: without one, rows can't be matched to a record and
// would all collapse into each other, silently dropping the other edits.
export async function queueUpdate(entity, payload) {
  if (payload?.serverId == null) throw new Error('Cannot queue an update without a server id.')
  const existing = await db.outbox
    .filter((o) => o.synced === SYNC.PENDING && o.op === 'update' && o.entity === entity && o.payload?.serverId === payload.serverId)
    .first()
  if (existing) {
    await db.outbox.update(existing.id, {
      payload: { ...existing.payload, ...payload },
      createdAt: new Date().toISOString(),
      attempts: 0, lastError: undefined,
    })
    return existing.id
  }
  return db.outbox.add({ entity, op: 'update', payload, createdAt: new Date().toISOString(), synced: SYNC.PENDING, attempts: 0 })
}

// Wipe all on-device data (queued + downloaded records). Server data and
// the login session are untouched.
export async function clearDeviceData() {
  return db.transaction('rw', db.tables, async () => {
    await Promise.all(db.tables.map((t) => t.clear()))
  })
}
export async function pendingCount() { return db.outbox.where('synced').equals(SYNC.PENDING).count() }

// Queued CREATEs for a set of entities, oldest first. Creates only — an update
// row mutates a record that already exists on the server, and the Deworming &
// Vitamin A sync must never do that.
export async function pendingCreates(entities) {
  if (!entities?.length) return []
  return (await db.outbox.where('synced').equals(SYNC.PENDING).toArray())
    .filter((o) => o.op === 'create' && entities.includes(o.entity))
    .sort((a, b) => a.id - b.id)
}
// Terminal rows: the server rejected them (422) or locked them (409). They are
// excluded from pendingCount — retrying would fail again — so they need their
// own count or they become invisible to the worker.
export async function attentionItems() {
  return db.outbox.filter((o) => NEEDS_ATTENTION.includes(o.synced)).toArray()
}
export async function attentionCount() { return (await attentionItems()).length }
// Locally stored, not-yet-synced creates — merged into lists so field
// workers can SEE what is stored on-device while offline. Pending outbox
// rows vanish from these merges the moment they sync (the row is deleted).
export async function pendingPayloads(entity) {
  return (await db.outbox.where('synced').equals(SYNC.PENDING).toArray())
    .filter((o) => o.entity === entity && o.op === 'create')
    .map((o) => ({ _outboxId: o.id, _queued: true, ...o.payload }))
}
export async function lastSync() { return (await db.meta.get('lastSync'))?.value || null }
export async function setLastSync(v) { return db.meta.put({ key: 'lastSync', value: v }) }
export async function getMeta(key) { return (await db.meta.get(key))?.value || null }
export async function setMeta(key, value) { return db.meta.put({ key, value }) }

// Offline preload ("download my barangay"): wholesale replace of a cached table.
export async function bulkReplace(table, rows) {
  return db.transaction('rw', db[table], async () => {
    await db[table].clear()
    if (rows?.length) await db[table].bulkAdd(rows)
  })
}

// Targeted preload ("download this household"): merge rows in without clearing
// anything already on the device. Matches on serverId so re-downloading the
// same household refreshes it in place instead of duplicating it.
export async function upsertRows(table, rows) {
  if (!rows?.length) return 0
  return db.transaction('rw', db[table], async () => {
    for (const row of rows) {
      const existing = row.serverId != null
        ? await db[table].where('serverId').equals(row.serverId).first()
        : null
      if (existing) await db[table].update(existing.id, row)
      else await db[table].add(row)
    }
    return rows.length
  })
}
export async function allRows(table) {
  try { return await db[table].toArray() } catch { return [] }
}
