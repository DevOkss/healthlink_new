export const roleSlug = (user) => user?.role?.slug || user?.role || ''

export const NAV_BY_ROLE = {
  admin: ['dashboard', 'users', 'clusters'],
  // Reviewing roles browse the field-record pages read-only; only BHW submits.
  'bhw-head': ['dashboard', 'users', 'submissions', 'households', 'wra', 'deworming', 'vitamin-a', 'family-planning'],
  // BHW exports from the record pages they already work in.
  bhw: ['dashboard', 'offline', 'households', 'wra', 'deworming', 'vitamin-a', 'family-planning', 'submissions'],
  rhm: ['dashboard', 'submissions', 'households', 'wra', 'deworming', 'vitamin-a', 'family-planning'],
  'rhm-head': ['dashboard', 'users', 'submissions', 'households', 'wra', 'deworming', 'vitamin-a', 'family-planning'],
  phn: ['dashboard', 'submissions', 'households', 'wra', 'deworming', 'vitamin-a', 'family-planning'],
}

export const canVisit = (user, key) => {
  const allowed = NAV_BY_ROLE[roleSlug(user)] || []
  return allowed.includes(key)
}
