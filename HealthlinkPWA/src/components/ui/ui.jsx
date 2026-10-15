import { Loader2 } from 'lucide-react'

/* Official Healthlink app icon (public/icon.png) as a rounded brand mark */
export function BrandMark({ size = 'h-9 w-9', rounded = 'rounded-lg', className = '' }) {
  return <img src="/icon.png" alt="Healthlink" className={`${size} ${rounded} object-cover ${className}`} />
}

/* CardBox pattern: flat bordered card, no shadow */
export function Card({ className = '', ...props }) {
  return <div className={`w-full rounded-xl border border-ld bg-white p-6 ${className}`} {...props} />
}

export function Button({ variant = 'default', size = 'md', className = '', ...props }) {
  const variants = {
    default: 'bg-primary text-white hover:bg-primary-emphasis',
    secondary: 'bg-lightprimary text-primary hover:bg-primary hover:text-white',
    outline: 'border border-ld bg-white text-slate-700 hover:border-primary hover:text-primary',
    danger: 'bg-error text-white hover:brightness-95',
  }
  const sizes = { sm: 'h-8 px-3 text-xs', md: 'h-10 px-5 text-sm', lg: 'h-11 px-6 text-sm', icon: 'h-10 w-10' }
  return (
    <button
      className={`inline-flex items-center justify-center gap-2 rounded-md font-medium transition-colors disabled:opacity-50 ${variants[variant] || variants.default} ${sizes[size] || sizes.md} ${className}`}
      {...props}
    />
  )
}

export function Badge({ tone = 'slate', ...props }) {
  const tones = {
    slate: 'bg-slate-100 text-slate-600',
    teal: 'bg-lightprimary text-primary',
    green: 'bg-lightsuccess text-emerald-700',
    amber: 'bg-lightwarning text-amber-700',
    red: 'bg-lighterror text-error',
    blue: 'bg-lightsecondary text-sky-700',
    violet: 'bg-violet-50 text-violet-700',
  }
  return (
    <span
      className={`inline-flex items-center gap-1 rounded-full border-0 px-2.5 py-1 text-xs font-medium ${tones[tone]} ${props.className || ''}`}
      {...props}
    />
  )
}

export function Spinner({ className = '' }) {
  return <Loader2 size={18} className={`animate-spin text-primary ${className}`} aria-label="loading" />
}

/* Inline background-refresh indicator for lists (shows during refetch) */
export function Updating({ fetching }) {
  if (!fetching) return null
  return (
    <span className="inline-flex items-center gap-1.5 rounded-full bg-lightprimary px-2.5 py-1 text-xs font-medium text-primary">
      <Loader2 size={13} className="animate-spin" /> Updating…
    </span>
  )
}

export function EmptyState({ title = 'No records', hint = '' }) {
  return (
    <div className="rounded-xl border border-dashed border-ld bg-white p-10 text-center">
      <p className="font-medium text-slate-800">{title}</p>
      {hint && <p className="mt-1 text-sm text-bodytext">{hint}</p>}
    </div>
  )
}

/* Breadcrumb-hero page header (lightsecondary band, no border) */
export function PageHeader({ title, subtitle, actions, crumbs, icon: Icon, tint = 'bg-white text-primary' }) {
  return (
    <div className="mb-6 rounded-xl bg-lightsecondary p-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="flex items-center gap-3.5">
          {Icon && (
            <span className={`flex h-11 w-11 shrink-0 items-center justify-center rounded-xl shadow-sm ${tint}`}>
              <Icon size={21} />
            </span>
          )}
          <div>
            {crumbs && <p className="mb-1 text-xs text-bodytext">{crumbs}</p>}
            <h1 className="card-title">{title}</h1>
            {subtitle && <p className="card-subtitle mt-0.5">{subtitle}</p>}
          </div>
        </div>
        {actions && <div className="flex flex-wrap items-center gap-2">{actions}</div>}
      </div>
    </div>
  )
}

/* Stat card with pastel icon tile */
export function StatCard({ label, value, hint, icon: Icon, tint = 'bg-lightprimary text-primary' }) {
  return (
    <Card className="flex items-center gap-4">
      {Icon && (
        <span className={`flex h-12 w-12 shrink-0 items-center justify-center rounded-xl ${tint}`}>
          <Icon size={22} />
        </span>
      )}
      <span>
        <span className="block text-xs text-bodytext">{label}</span>
        <span className="block text-2xl font-bold text-slate-900">{value}</span>
        {hint && <span className="block text-xs text-bodytext">{hint}</span>}
      </span>
    </Card>
  )
}
