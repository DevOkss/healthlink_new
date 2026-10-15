import { useState } from 'react'

export function useModal(initial = false) {
  const [open, setOpen] = useState(initial)
  return { open, openModal: () => setOpen(true), close: () => setOpen(false), setOpen }
}
