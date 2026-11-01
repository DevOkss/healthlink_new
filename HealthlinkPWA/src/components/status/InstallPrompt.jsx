import { useEffect, useState } from 'react'
import { Download } from 'lucide-react'
import { BrandMark, Button, Spinner } from '../ui/ui'
import { Modal } from '../modals/Modal'

const INSTALLED_KEY = 'healthlink:pwa-installed'

let deferredPrompt = null
const listeners = new Set()

const isStandalone = () => (
  window.matchMedia?.('(display-mode: standalone)').matches
  || window.matchMedia?.('(display-mode: fullscreen)').matches
  || window.navigator.standalone === true
)

if (typeof window !== 'undefined') {
  window.addEventListener('beforeinstallprompt', (event) => {
    event.preventDefault()
    deferredPrompt = event
    for (const listener of listeners) listener(event)
  })
  window.addEventListener('appinstalled', () => {
    deferredPrompt = null
    localStorage.setItem(INSTALLED_KEY, '1')
    for (const listener of listeners) listener(null)
  })
}

export function InstallPrompt() {
  const [prompt, setPrompt] = useState(null)
  const [open, setOpen] = useState(false)
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    if (isStandalone() || localStorage.getItem(INSTALLED_KEY)) return undefined
    const onChange = (event) => {
      setPrompt(event)
      setOpen(!!event)
    }
    listeners.add(onChange)
    if (deferredPrompt) onChange(deferredPrompt)
    return () => { listeners.delete(onChange) }
  }, [])

  const install = async () => {
    if (!prompt) return
    setBusy(true)
    try {
      await prompt.prompt()
      const choice = await prompt.userChoice
      if (choice.outcome === 'accepted') localStorage.setItem(INSTALLED_KEY, '1')
    } finally {
      setPrompt(null)
      setOpen(false)
      setBusy(false)
    }
  }

  if (!open || !prompt) return null

  return (
    <Modal
      open
      onClose={() => setOpen(false)}
      title="Install Healthlink"
      size="sm"
      actions={<>
        <Button type="button" variant="outline" onClick={() => setOpen(false)} disabled={busy}>Not now</Button>
        <Button type="button" onClick={install} disabled={busy}>
          {busy ? <><Spinner className="text-white" /> Installing…</> : <><Download size={14} /> Install app</>}
        </Button>
      </>}
    >
      <div className="flex flex-col items-center text-center">
        <BrandMark size="h-16 w-16" />
        <p className="mt-4 text-sm font-semibold text-slate-800">Add Healthlink to your device</p>
        <p className="mt-1 text-sm text-bodytext">
          Open it from your home screen like a native app, with offline access to the records you collect.
        </p>
      </div>
    </Modal>
  )
}
