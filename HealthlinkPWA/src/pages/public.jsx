import { useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import {
  WifiOff, GitBranch, BarChart3, FileSpreadsheet, ArrowRight,
  ClipboardCheck, UserCheck, Stethoscope, Award, MapPin, ShieldCheck, Eye, EyeOff,
} from 'lucide-react'
import { useAuth } from '../services/auth'
import { AuthLayout } from '../app/layouts'
import { Button, Card, Badge, BrandMark, Spinner } from '../components/ui/ui'
import { useToast } from '../components/ui/Toaster'
import { Field } from '../components/modals/Modal'
import { inputCls } from '../lib/form'

const STATS = [
  { value: '55', label: 'Barangays covered' },
  { value: '10', label: 'Clusters coordinated' },
  { value: '100%', label: 'Offline-capable BHW tools' },
  { value: '4-step', label: 'Validated workflow' },
]

const FEATURES = [
  { icon: WifiOff, tint: 'bg-lightprimary text-primary', title: 'Offline-first BHW workflows', text: 'Collect household, family, and family-member data with no signal. Records queue in IndexedDB and sync when connectivity returns.' },
  { icon: GitBranch, tint: 'bg-lightsecondary text-sky-700', title: 'BHW → Head → RHM → PHN', text: 'Every submission is reviewed, returned, or forwarded with remarks. Only PHN-received records become official.' },
  { icon: BarChart3, tint: 'bg-violet-50 text-violet-700', title: 'Masterlist, analytics & reports', text: 'Calendar-year filtered coverage stats and Excel/PDF reports derived from finalized data — never a second manual database.' },
  { icon: ShieldCheck, tint: 'bg-lightsuccess text-emerald-700', title: 'Single master record', text: 'One household/family-member record; deworming, Vitamin A, and family planning reference family members instead of duplicating them.' },
  { icon: MapPin, tint: 'bg-lightwarning text-amber-700', title: 'Cluster · Barangay · Purok', text: 'Role-scoped access by organizational unit, with free-text purok assignments for BHWs.' },
  { icon: FileSpreadsheet, tint: 'bg-lighterror text-error', title: 'Excel & PDF reports', text: 'Consistent headers, totals, and metadata with filters for year, cluster, barangay, service, and date range.' },
]

const STEPS = [
  { icon: ClipboardCheck, title: 'BHW collects', text: 'Households, families, family members & services — online or offline.' },
  { icon: UserCheck, title: 'BHW Head reviews', text: 'Returns for correction or forwards to the RHM.' },
  { icon: Stethoscope, title: 'RHM validates', text: 'Clinical validation, then forward to the PHN.' },
  { icon: Award, title: 'PHN receives', text: 'Receipt seals the official record for reports.' },
]

export function LandingPage() {
  return (
    <div className="min-h-screen bg-white">
      {/* Top bar */}
      <header className="mx-auto flex max-w-6xl items-center justify-between px-4 py-4 sm:px-6">
        <span className="flex items-center gap-2.5">
          <BrandMark />
          <span className="text-lg font-bold text-slate-900">Healthlink</span>
        </span>
        <span className="flex items-center gap-2">
          <Badge tone="teal">Tangub City</Badge>
          <Link to="/login" className="inline-flex h-10 items-center gap-1.5 rounded-md bg-primary px-5 text-sm font-medium text-white hover:bg-primary-emphasis">
            Sign In <ArrowRight size={15} />
          </Link>
        </span>
      </header>

      {/* Hero */}
      <section className="relative overflow-hidden bg-primary">
        <div className="dot-grid absolute inset-0" />
        <div className="absolute -right-24 top-10 h-72 w-72 rounded-full bg-white/10" />
        <div className="absolute -bottom-32 left-1/4 h-80 w-80 rounded-full bg-black/10" />
        <div className="relative mx-auto grid max-w-6xl gap-10 px-4 py-16 sm:px-6 lg:grid-cols-2 lg:py-20">
          <div className="flex flex-col justify-center">
            <Badge tone="teal" className="!bg-white/15 !text-white">Community Health Information System</Badge>
            <h1 className="mt-4 text-4xl font-bold leading-tight !text-white sm:text-5xl">
              From purok to province — one health record.
            </h1>
            <p className="mt-4 max-w-lg leading-relaxed text-teal-50">
              Healthlink unifies BHWs, RHMs, and PHNs in Tangub City around a single
              household/family-member master record, with offline collection, validated
              submissions, and official analytics.
            </p>
            <div className="mt-7 flex flex-wrap gap-3">
              <Link to="/login" className="inline-flex h-11 items-center gap-2 rounded-md bg-white px-6 text-sm font-semibold text-primary hover:bg-teal-50">
                Sign In <ArrowRight size={16} />
              </Link>
              <a href="#workflow" className="inline-flex h-11 items-center rounded-md border border-white/40 px-6 text-sm font-medium text-white hover:bg-white/10">
                How it works
              </a>
            </div>
            <div className="mt-10 grid max-w-lg grid-cols-2 gap-6 sm:grid-cols-4">
              {STATS.map((s) => (
                <div key={s.label}>
                  <p className="text-2xl font-bold text-white">{s.value}</p>
                  <p className="text-xs text-teal-100">{s.label}</p>
                </div>
              ))}
            </div>
          </div>
          {/* Workflow mini-card */}
          <div className="flex items-center">
            <div className="w-full rounded-xl border border-white/20 bg-white/10 p-6 backdrop-blur">
              <p className="text-sm font-semibold uppercase tracking-wider text-teal-100">Validation path</p>
              <div className="mt-4 space-y-3">
                {['BHW submits records', 'BHW Head reviews & forwards', 'RHM validates & forwards', 'PHN receives → official'].map((t, i) => (
                  <div key={t} className="flex items-center gap-3 rounded-lg bg-white p-3.5 shadow-sm">
                    <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-lightprimary text-sm font-bold text-primary">{i + 1}</span>
                    <span className="text-sm font-medium text-slate-800">{t}</span>
                  </div>
                ))}
              </div>
            </div>
          </div>
        </div>
        <svg viewBox="0 0 1440 56" className="relative block w-full text-white" preserveAspectRatio="none" aria-hidden="true">
          <path d="M0,32 C360,64 1080,0 1440,32 L1440,56 L0,56 Z" fill="currentColor" />
        </svg>
      </section>

      {/* Features */}
      <section className="mx-auto max-w-6xl px-4 py-16 sm:px-6">
        <p className="text-center text-xs font-bold uppercase tracking-widest text-primary">Key features</p>
        <h2 className="mx-auto mt-2 max-w-xl text-center text-3xl font-bold">Everything a community health program needs</h2>
        <div className="mt-10 grid gap-6 md:grid-cols-2 lg:grid-cols-3">
          {FEATURES.map((f) => (
            <Card key={f.title} className="transition-shadow hover:shadow-md">
              <span className={`flex h-12 w-12 items-center justify-center rounded-xl ${f.tint}`}><f.icon size={22} /></span>
              <h3 className="mt-4 font-semibold">{f.title}</h3>
              <p className="mt-1.5 text-sm leading-relaxed text-bodytext">{f.text}</p>
            </Card>
          ))}
        </div>
      </section>

      {/* Workflow */}
      <section id="workflow" className="bg-[#f4f7fa]">
        <div className="mx-auto max-w-6xl px-4 py-16 sm:px-6">
          <p className="text-center text-xs font-bold uppercase tracking-widest text-primary">Workflow</p>
          <h2 className="mx-auto mt-2 max-w-xl text-center text-3xl font-bold">Validated at every step</h2>
          <div className="mt-10 grid gap-6 sm:grid-cols-2 lg:grid-cols-4">
            {STEPS.map((s, i) => (
              <Card key={s.title} className="relative">
                <span className="absolute right-5 top-5 text-4xl font-bold text-slate-100">{i + 1}</span>
                <span className="flex h-12 w-12 items-center justify-center rounded-xl bg-lightprimary text-primary"><s.icon size={22} /></span>
                <h3 className="mt-4 font-semibold">{s.title}</h3>
                <p className="mt-1.5 text-sm text-bodytext">{s.text}</p>
              </Card>
            ))}
          </div>
        </div>
      </section>

      {/* CTA + footer */}
      <section className="mx-auto max-w-6xl px-4 py-16 sm:px-6">
        <div className="relative overflow-hidden rounded-xl bg-dark p-10 text-center">
          <div className="dot-grid absolute inset-0 opacity-60" />
          <h2 className="relative text-2xl font-bold !text-white sm:text-3xl">Ready to digitize your barangay health records?</h2>
          <p className="relative mx-auto mt-2 max-w-md text-sm text-slate-300">Sign in with your assigned BHW, RHM, or PHN account to get started.</p>
          <Link to="/login" className="relative mt-6 inline-flex h-11 items-center gap-2 rounded-md bg-primary px-8 text-sm font-semibold text-white hover:bg-primary-emphasis">
            Sign In <ArrowRight size={16} />
          </Link>
        </div>
        <footer className="mt-10 flex flex-col items-center justify-between gap-3 border-t border-ld pt-6 text-xs text-bodytext sm:flex-row">
          <span className="flex items-center gap-2">
            <BrandMark size="h-6 w-6" rounded="rounded-md" />
            Healthlink · Tangub City Health Office
          </span>
          <span>Offline-first PWA · {new Date().getFullYear()}</span>
        </footer>
      </section>
    </div>
  )
}

export function LoginPage() {
  const { login } = useAuth()
  const toast = useToast()
  const nav = useNavigate()
  const [username, setUsername] = useState('')
  const [password, setPassword] = useState('')
  const [show, setShow] = useState(false)
  const [busy, setBusy] = useState(false)
  return (
    <AuthLayout>
      <Card className="w-full max-w-[440px] !border-0 shadow-lg">
        <BrandMark size="h-11 w-11" rounded="rounded-xl" className="lg:hidden" />
        <h1 className="mt-3 text-2xl font-bold">Welcome back</h1>
        <p className="mt-1 text-sm text-bodytext">Sign in to your Healthlink account</p>
        <form
          className="mt-6 space-y-4"
          onSubmit={async (e) => {
            e.preventDefault(); setBusy(true)
            try { await login(username, password); nav('/dashboard') }
            catch (ex) { toast.error(ex.response?.data?.message || 'Login failed — check your credentials.') }
            finally { setBusy(false) }
          }}
        >
          <Field label="Username">
            <input className={inputCls} value={username} onChange={(e) => setUsername(e.target.value)} type="text" required autoComplete="username" placeholder="e.g. jdelacruz" />
          </Field>
          <Field label="Password">
            <div className="relative">
              <input className={`${inputCls} pr-12`} value={password} onChange={(e) => setPassword(e.target.value)} type={show ? 'text' : 'password'} required autoComplete="current-password" placeholder="••••••••" />
              <button type="button" onClick={() => setShow(!show)} className="absolute right-2 top-1/2 -translate-y-1/2 rounded p-1.5 text-bodytext hover:text-primary" aria-label={show ? 'Hide password' : 'Show password'}>
                {show ? <EyeOff size={17} /> : <Eye size={17} />}
              </button>
            </div>
          </Field>
          <Button disabled={busy} className="w-full !h-11">{busy ? <><Spinner className="text-white" /> Signing in…</> : 'Sign In'}</Button>
          <p className="text-center text-xs text-bodytext">Accounts are created by your BHW Head, RHM Head, or Admin.</p>
        </form>
      </Card>
    </AuthLayout>
  )
}
