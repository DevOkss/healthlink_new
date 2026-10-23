export const roleSlug = (user) => user?.role?.slug || user?.role || ''

export const NAV_BY_ROLE = {
  admin: ['dashboard', 'users', 'clusters'],
  // Reviewing roles read the unified official record feed instead of WRA —
  // they don't collect FP data, so they need every record type in one place.
  'bhw-head': ['dashboard', 'users', 'submissions', 'records', 'eligibility', 'analytics', 'reports'],
  // BHW exports from the record pages they already work in, so no /reports.
  bhw: ['dashboard', 'offline', 'households', 'wra', 'eligibility', 'deworming', 'vitamin-a', 'family-planning', 'submissions', 'analytics'],
  rhm: ['dashboard', 'submissions', 'records', 'eligibility', 'analytics', 'reports'],
  'rhm-head': ['dashboard', 'users', 'submissions', 'records', 'eligibility', 'analytics', 'reports'],
  phn: ['dashboard', 'submissions', 'records', 'eligibility', 'analytics', 'reports'],
}

export const canVisit = (user, key) => {
  const allowed = NAV_BY_ROLE[roleSlug(user)] || []
  return allowed.includes(key)
}
