// "1970-12-04T00:00:00.000000Z" -> "December 4, 1970".
// Parses the calendar date without timezone shifting.
export function formatDate(value) {
  if (!value) return '—'
  const m = String(value).match(/^(\d{4})-(\d{2})-(\d{2})/)
  if (!m) {
    const d = new Date(value)
    return Number.isNaN(d.getTime()) ? String(value) : d.toLocaleDateString('en-US', { year: 'numeric', month: 'long', day: 'numeric' })
  }
  const d = new Date(+m[1], +m[2] - 1, +m[3])
  return d.toLocaleDateString('en-US', { year: 'numeric', month: 'long', day: 'numeric' })
}

// Birth date -> "5 yrs old" / "8 mos old".
export function formatAge(birthDate, at = new Date()) {
  if (!birthDate) return '—'
  const b = new Date(typeof birthDate === 'string' ? birthDate.slice(0, 10) + 'T00:00:00' : birthDate)
  const now = at instanceof Date ? at : new Date(at)
  if (Number.isNaN(b.getTime())) return '—'
  let months = (now.getFullYear() - b.getFullYear()) * 12 + (now.getMonth() - b.getMonth())
  if (now.getDate() < b.getDate()) months--
  if (months < 0) return '—'
  if (months < 12) return `${months} mo${months === 1 ? '' : 's'} old`
  const years = Math.floor(months / 12)
  return `${years} yr${years === 1 ? '' : 's'} old`
}
