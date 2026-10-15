export const roleSlug = (user) => user?.role?.slug || user?.role || ''

export const NAV_BY_ROLE = {
  admin: ['dashboard', 'users', 'clusters', 'wra'],
  // Reviewing roles read the unified official record feed instead of WRA —
  // they don't collect FP data, so they need every record type in one place.
  'bhw-head': ['dashboard', 'users', 'submissions', 'records', 'analytics', 'reports'],
  // BHW exports from the record pages they already work in, so no /reports.
  bhw: ['dashboard', 'offline', 'households', 'wra', 'deworming', 'vitamin-a', 'family-planning', 'submissions', 'analytics'],
  rhm: ['dashboard', 'submissions', 'records', 'analytics', 'reports'],
  'rhm-head': ['dashboard', 'users', 'submissions', 'records', 'analytics', 'reports'],
  phn: ['dashboard', 'submissions', 'records', 'analytics', 'reports'],
}

export const canVisit = (user, key) => {
  const allowed = NAV_BY_ROLE[roleSlug(user)] || []
  return allowed.includes(key)
}
