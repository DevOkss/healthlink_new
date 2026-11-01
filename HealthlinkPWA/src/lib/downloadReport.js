import api from '../services/api'

// Downloads a report through the authenticated axios instance.
//
// A plain window.open() cannot be used here: it navigates without the
// Authorization header, so Sanctum treats it as unauthenticated and tries to
// redirect to a `login` route that this API-only app does not define
// (RouteNotFoundException). Fetching the bytes with the bearer token and
// saving them locally also avoids popup blockers.
const filenameFrom = (disposition, fallback) => {
  const star = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(disposition || '')
  return star ? decodeURIComponent(star[1].trim()) : fallback
}

export async function downloadReport(report, format, params = {}) {
  const clean = Object.fromEntries(
    Object.entries(params).filter(([, v]) => v !== undefined && v !== null && v !== ''),
  )
  const res = await api.get(`/reports/surveys/${report}/${format}`, {
    params: clean,
    responseType: 'blob',
  })

  // The API's format name is "excel", but the saved file must carry the real
  // Excel extension. Cross-origin responses may also hide Content-Disposition,
  // in which case this fallback is what names the file.
  const ext = format === 'excel' ? 'xlsx' : format
  const fallback = `healthlink-${report}.${ext}`
  const name = filenameFrom(res.headers?.['content-disposition'], fallback)
    .replace(/\.excel$/i, '.xlsx')
  const url = URL.createObjectURL(res.data)
  const a = document.createElement('a')
  a.href = url
  a.download = name
  a.rel = 'noopener'
  document.body.appendChild(a)
  a.click()
  a.remove()
  // Revoking immediately can cancel the download in some browsers.
  setTimeout(() => URL.revokeObjectURL(url), 4000)
  return name
}