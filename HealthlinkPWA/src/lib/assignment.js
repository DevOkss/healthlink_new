// BHW assignment (barangays + pivot puroks) cached on-device at login so
// offline screens can still lock barangay/purok to the assignment.
const KEY = 'healthlink_assignment'

export function cacheAssignment(barangays) {
  try {
    localStorage.setItem(KEY, JSON.stringify(Array.isArray(barangays) ? barangays : []))
  } catch { /* storage unavailable */ }
}

export function cachedAssignment() {
  try {
    const raw = localStorage.getItem(KEY)
    const parsed = raw ? JSON.parse(raw) : []
    return Array.isArray(parsed) ? parsed : []
  } catch {
    return []
  }
}

export function clearAssignment() {
  try { localStorage.removeItem(KEY) } catch { /* ignore */ }
}
