import { useState } from 'react'
import { Link, NavLink, useNavigate } from 'react-router-dom'
import {
  LayoutDashboard, Home, Users, Syringe, Pill, HeartHandshake,
  ClipboardList, BarChart3, FileText, Menu, X, LogOut, Network, Download, Venus, Database, UserCheck,
} from 'lucide-react'
import { useAuth } from '../services/auth'
import { roleSlug } from '../lib/role'
import { BrandMark } from '../components/ui/ui'
import { BUILD_ID } from '../lib/build'
import { SyncBadge } from '../components/status/SyncBadge'
import { NotificationBell } from '../components/status/Notifications'
import { ServerBanner } from '../components/status/ServerBanner'

const ALL_ITEMS = {
  dashboard: { to: '/dashboard', label: 'Dashboard', icon: LayoutDashboard },
  households: { to: '/households', label: 'Households', icon: Home },
  offline: { to: '/data-collection', label: 'Data Collection', icon: Download },
  deworming: { to: '/deworming', label: 'Deworming', icon: Syringe },
  'vitamin-a': { to: '/vitamin-a', label: 'Vitamin A', icon: Pill },
  'family-planning': { to: '/family-planning', label: 'Family Planning', icon: HeartHandshake },
  users: { to: '/users', label: 'Users', icon: Users },
  clusters: { to: '/clusters', label: 'Clusters & Barangays', icon: Network },
  submissions: { to: '/submissions', label: 'Submissions', icon: ClipboardList },
  wra: { to: '/wra', label: 'WRA', icon: Venus },
  eligibility: { to: '/eligibility', label: 'Eligibility', icon: UserCheck },
  records: { to: '/records', label: 'All Records', icon: Database },
  analytics: { to: '/analytics', label: 'Analytics', icon: BarChart3 },
  reports: { to: '/reports', label: 'Reports', icon: FileText },
}

const SECTIONS_BY_ROLE = {
  admin: [
    { heading: 'Overview', keys: ['dashboard'] },
    { heading: 'Manage', keys: ['users', 'clusters'] },
  ],
  'bhw-head': [
    { heading: 'Overview', keys: ['dashboard'] },
    { heading: 'Manage', keys: ['users'] },
    { heading: 'Workflow', keys: ['submissions', 'records', 'eligibility'] },
    { heading: 'Insights', keys: ['analytics', 'reports'] },
  ],
  bhw: [
    { heading: 'Overview', keys: ['dashboard'] },
    { heading: 'Collect', keys: ['offline'] },
    { heading: 'Field Records', keys: ['households', 'wra', 'eligibility', 'deworming', 'vitamin-a', 'family-planning'] },
    { heading: 'My Submissions', keys: ['submissions'] },
    { heading: 'Insights', keys: ['analytics'] },
  ],
  rhm: [
    { heading: 'Overview', keys: ['dashboard'] },
    { heading: 'Workflow', keys: ['submissions', 'records', 'eligibility'] },
    { heading: 'Insights', keys: ['analytics', 'reports'] },
  ],
  'rhm-head': [
    { heading: 'Overview', keys: ['dashboard'] },
    { heading: 'Manage', keys: ['users'] },
    { heading: 'Workflow', keys: ['submissions', 'records', 'eligibility'] },
    { heading: 'Insights', keys: ['analytics', 'reports'] },
  ],
  phn: [
    { heading: 'Overview', keys: ['dashboard'] },
    { heading: 'Workflow', keys: ['submissions', 'records', 'eligibility'] },
    { heading: 'Insights', keys: ['analytics', 'reports'] },
  ],
}

const USERS_LABEL = { 'bhw-head': 'BHW Members', 'rhm-head': 'RHM Members', admin: 'Users' }

function Brand() {
  return (
    <Link to="/" className="flex items-center gap-2.5 px-6 py-5">
      <BrandMark />
      <span className="text-lg font-bold text-slate-900">Healthlink</span>
    </Link>
  )
}

function SidebarNav({ slug, onNavigate }) {
  const sections = SECTIONS_BY_ROLE[slug] || SECTIONS_BY_ROLE.bhw
  return (
    <nav className="px-4 pb-6">
      {sections.map((s) => (
        <div key={s.heading}>
          <p className="side-heading">{s.heading}</p>
          {s.keys.map((key) => {
            const it = { ...ALL_ITEMS[key] }
            if (key === 'users' && USERS_LABEL[slug]) it.label = USERS_LABEL[slug]
            return (
              <NavLink
                key={key}
                to={it.to}
                onClick={onNavigate}
                className={({ isActive }) => `side-link mb-0.5 ${isActive ? 'side-link-active' : ''}`}
              >
                <it.icon size={19} strokeWidth={1.8} />
                {it.label}
              </NavLink>
            )
          })}
        </div>
      ))}
      {/* Only BHW collect in the field (§12), so only they have a queue to sync. */}
      {slug === 'bhw' && (
        <div className="mt-8 rounded-lg bg-lightprimary p-5">
          <p className="text-sm font-semibold text-slate-900">Offline-first</p>
          <p className="mt-1 text-xs leading-relaxed text-bodytext">
            Collect data without internet. It syncs when you're back online.
          </p>
        </div>
      )}
      <p className="mt-4 px-3 text-[10px] text-slate-300">build {BUILD_ID}</p>
    </nav>
  )
}

function AvatarMenu({ user, roleName, initials }) {
  const { logout } = useAuth()
  const nav = useNavigate()
  const [open, setOpen] = useState(false)
  return (
    <span className="relative">
      <button onClick={() => setOpen(!open)} className="flex items-center gap-2 rounded-full p-0.5 hover:bg-slate-100" aria-label="Account menu">
        <span className="flex h-9 w-9 items-center justify-center rounded-full bg-lightprimary text-xs font-bold text-primary">
          {initials}
        </span>
        <span className="hidden text-left leading-tight md:block">
          <span className="block max-w-[140px] truncate text-sm font-medium text-slate-800">{user?.name}</span>
          <span className="block text-xs text-bodytext">{String(roleName).toUpperCase()}</span>
        </span>
      </button>
      {open && (
        <>
          <span className="fixed inset-0 z-40" onClick={() => setOpen(false)} />
          <div className="absolute right-0 z-50 mt-2 w-56 overflow-hidden rounded-xl border border-ld bg-white shadow-lg">
            <div className="border-b border-ld px-4 py-3">
              <p className="truncate text-sm font-semibold text-slate-900">{user?.name}</p>
              <p className="text-xs text-bodytext">{roleName} · {user?.username}</p>
            </div>
            <button
              onClick={async () => { setOpen(false); await logout(); nav('/login') }}
              className="flex w-full items-center gap-2 px-4 py-3 text-sm text-bodytext hover:bg-lighterror hover:text-error"
            >
              <LogOut size={16} /> Logout
            </button>
          </div>
        </>
      )}
    </span>
  )
}

export function AppLayout({ children }) {
  const { user } = useAuth()
  const [mobileOpen, setMobileOpen] = useState(false)
  const slug = roleSlug(user)
  const roleName = user?.role?.name || user?.role || ''
  const initials = (user?.name || 'H').split(' ').map((w) => w[0]).slice(0, 2).join('').toUpperCase()

  return (
    <div className="min-h-screen">
      {/* Desktop sidebar */}
      <aside className="fixed left-0 top-0 z-10 hidden h-screen w-[270px] overflow-y-auto border-r border-ld bg-white xl:block">
        <Brand />
        <SidebarNav slug={slug} />
      </aside>

      {/* Mobile drawer */}
      {mobileOpen && (
        <div className="fixed inset-0 z-40 xl:hidden">
          <div className="absolute inset-0 bg-black/40" onClick={() => setMobileOpen(false)} />
          <aside className="absolute left-0 top-0 h-full w-64 overflow-y-auto bg-white shadow-xl">
            <div className="flex items-center justify-between">
              <Brand />
              <button onClick={() => setMobileOpen(false)} className="mr-3 rounded-full p-2 hover:bg-slate-100" aria-label="Close menu">
                <X size={18} />
              </button>
            </div>
            <SidebarNav slug={slug} onNavigate={() => setMobileOpen(false)} />
          </aside>
        </div>
      )}

      <div className="xl:ml-[270px]">
        {/* Header */}
        <header className="sticky top-0 z-[5] border-b border-ld bg-white/95 backdrop-blur">
          <div className="mx-auto flex max-w-6xl items-center justify-between gap-3 px-4 py-3 sm:px-6">
            <div className="flex items-center gap-2">
              <button onClick={() => setMobileOpen(true)} className="rounded-full p-2 hover:bg-lightprimary hover:text-primary xl:hidden" aria-label="Open menu">
                <Menu size={20} />
              </button>
              <span className="xl:hidden">
                <BrandMark size="h-8 w-8" />
              </span>
              <span className="hidden text-sm text-bodytext sm:block">
                Tangub City · <span className="font-medium text-slate-700">{new Date().getFullYear()}</span>
              </span>
            </div>
            <div className="flex items-center gap-1.5">
              {/* BHW only: the offline queue exists for field collectors. */}
              {slug === 'bhw' && <SyncBadge compact />}
              <NotificationBell />
              <AvatarMenu user={user} roleName={roleName} initials={initials} />
            </div>
          </div>
        </header>

        <ServerBanner />
        <main className="mx-auto max-w-6xl px-4 py-6 sm:px-6">{children}</main>
      </div>
    </div>
  )
}

export function AuthLayout({ children }) {
  return (
    <div className="grid min-h-screen lg:grid-cols-2">
      <div className="relative hidden flex-col justify-between overflow-hidden bg-primary p-10 text-white lg:flex">
        <div className="dot-grid absolute inset-0" />
        <div className="absolute -right-24 -top-24 h-72 w-72 rounded-full bg-white/10" />
        <div className="absolute -bottom-28 -left-16 h-80 w-80 rounded-full bg-black/10" />
        <div className="relative flex items-center gap-2.5">
          <BrandMark size="h-10 w-10" rounded="rounded-xl" />
          <span className="text-xl font-bold">Healthlink</span>
        </div>
        <div className="relative">
          <h1 className="max-w-md text-3xl font-bold leading-snug">
            Community health records, from purok to province.
          </h1>
          <p className="mt-3 max-w-md text-sm leading-relaxed text-teal-50">
            Unified household and health-service system for BHWs, RHMs, and PHNs
            in Tangub City — offline-first, validated at every step.
          </p>
          <ul className="mt-6 space-y-2.5 text-sm">
            {['Offline data collection with sync queue', 'BHW → Head → RHM → PHN validation', 'Official masterlist, analytics & reports'].map((t) => (
              <li key={t} className="flex items-center gap-2.5">
                <span className="flex h-5 w-5 items-center justify-center rounded-full bg-white/20 text-xs">✓</span> {t}
              </li>
            ))}
          </ul>
        </div>
        <p className="relative text-xs text-teal-100">Tangub City Health Office · {new Date().getFullYear()}</p>
      </div>
      <div className="flex items-center justify-center bg-lightprimary/40 p-6">{children}</div>
    </div>
  )
}
