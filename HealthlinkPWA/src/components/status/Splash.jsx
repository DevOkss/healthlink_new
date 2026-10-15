import { useEffect, useState } from 'react'

// Full-screen branded splash shown on every app visit (official icon only).
// Fades out after a beat so the PWA feels native on launch.
export function Splash() {
  const [phase, setPhase] = useState('in') // in -> out -> gone

  useEffect(() => {
    const t1 = setTimeout(() => setPhase('out'), 1500)
    const t2 = setTimeout(() => setPhase('gone'), 2100)
    return () => { clearTimeout(t1); clearTimeout(t2) }
  }, [])

  if (phase === 'gone') return null

  return (
    <div
      className={`fixed inset-0 z-[100] flex flex-col items-center justify-center bg-primary transition-opacity duration-500 ${phase === 'out' ? 'pointer-events-none opacity-0' : 'opacity-100'}`}
      aria-hidden="true"
    >
      <div className="dot-grid absolute inset-0" />
      <div className="absolute -right-24 -top-24 h-72 w-72 rounded-full bg-white/10" />
      <div className="absolute -bottom-28 -left-16 h-80 w-80 rounded-full bg-black/10" />
      <img
        src="/icon.png"
        alt=""
        className="splash-zoom relative h-28 w-28 rounded-3xl object-cover shadow-2xl"
      />
      <p className="relative mt-5 text-2xl font-bold text-white">Healthlink</p>
      <p className="relative mt-1 text-xs font-medium uppercase tracking-[0.3em] text-teal-100">Tangub City</p>
      <div className="relative mt-8 w-40">
        <div className="splash-bar h-1 overflow-hidden rounded-full bg-white/30">
          <div className="splash-bar-fill h-full w-1/3 rounded-full bg-white" />
        </div>
      </div>
    </div>
  )
}
