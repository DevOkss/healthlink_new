import { useState } from 'react'
import { Download, FileSpreadsheet } from 'lucide-react'
import { Button } from '../ui/ui'
import { roleSlug } from '../../lib/role'
import { downloadReport } from '../../lib/downloadReport'
import { useAuth } from '../../services/auth'
import { useToast } from '../ui/Toaster'

// BHW exports from the page they are already on rather than from a separate
// Reports screen — their whole workflow is these record pages. Roles that
// supervise keep /reports, so the control stays hidden for them.
export function ExportButton({ report, params = {}, service, label = 'Export' }) {
  const { user } = useAuth()
  const toast = useToast()
  const [busy, setBusy] = useState(null)

  if (roleSlug(user) !== 'bhw') return null

  const run = async (format) => {
    setBusy(format)
    try {
      const merged = { ...params }
      if (service) merged.service = service
      const name = await downloadReport(report, format, merged)
      toast.success(`Downloaded ${name}`)
    } catch (e) {
      // A blob response can still carry a JSON error body.
      const body = e.response?.data
      const msg = (body && typeof body === 'object' && (body.message || body.error)) || e.response?.statusText || e.message
      toast.error(msg || 'Export failed.')
    } finally {
      setBusy(null)
    }
  }

  return (
    <span className="flex items-center gap-1.5">
      <span className="text-xs font-normal text-bodytext">{label}</span>
      <Button size="sm" variant="outline" disabled={!!busy} onClick={() => run('excel')} title="Download as Excel">
        <FileSpreadsheet size={14} /> {busy === 'excel' ? 'Preparing…' : 'Excel'}
      </Button>
      <Button size="sm" variant="outline" disabled={!!busy} onClick={() => run('pdf')} title="Download as PDF">
        <Download size={14} /> {busy === 'pdf' ? 'Preparing…' : 'PDF'}
      </Button>
    </span>
  )
}