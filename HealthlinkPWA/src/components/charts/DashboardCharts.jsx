import {
  ResponsiveContainer, BarChart, Bar, XAxis, YAxis, CartesianGrid,
  Tooltip, Legend, PieChart, Pie, Cell,
} from 'recharts'
import { Card } from '../ui/ui'

const CHART_COLORS = ['#0f766e', '#0284c7', '#7c3aed', '#d97706', '#059669', '#dc2626']

export function ChartCard({ title, subtitle, children, className = '' }) {
  return (
    <Card className={className}>
      <h3 className="card-title">{title}</h3>
      {subtitle && <p className="mt-0.5 text-xs text-bodytext">{subtitle}</p>}
      <div className="mt-4 h-60 w-full">{children}</div>
    </Card>
  )
}

export function BarChartCard({ title, subtitle, data, xKey = 'name', bars, angle = 0 }) {
  const list = bars || [{ key: 'value', label: 'Total', color: CHART_COLORS[0] }]
  return (
    <ChartCard title={title} subtitle={subtitle}>
      <ResponsiveContainer width="100%" height="100%">
        <BarChart data={data} margin={{ top: 4, right: 8, left: -18, bottom: angle ? 24 : 4 }}>
          <CartesianGrid strokeDasharray="3 3" stroke="#e2e8f0" vertical={false} />
          <XAxis dataKey={xKey} tick={{ fontSize: 11, fill: '#64748b' }} interval={0}
            angle={angle} textAnchor={angle ? 'end' : 'middle'} height={angle ? 56 : 30} />
          <YAxis allowDecimals={false} tick={{ fontSize: 11, fill: '#64748b' }} />
          <Tooltip cursor={{ fill: '#f1f5f9' }} />
          {list.length > 1 && <Legend wrapperStyle={{ fontSize: 11 }} />}
          {list.map((b) => (
            <Bar key={b.key} dataKey={b.key} name={b.label} fill={b.color} radius={[4, 4, 0, 0]} maxBarSize={44} />
          ))}
        </BarChart>
      </ResponsiveContainer>
    </ChartCard>
  )
}

export function PieChartCard({ title, subtitle, data, nameKey = 'name', valueKey = 'value', colors = CHART_COLORS }) {
  return (
    <ChartCard title={title} subtitle={subtitle}>
      <ResponsiveContainer width="100%" height="100%">
        <PieChart>
          <Pie data={data} dataKey={valueKey} nameKey={nameKey} cx="50%" cy="46%" outerRadius={78} innerRadius={38} paddingAngle={2}>
            {data.map((row, i) => <Cell key={row[nameKey] ?? i} fill={colors[i % colors.length]} />)}
          </Pie>
          <Tooltip />
          <Legend wrapperStyle={{ fontSize: 11 }} />
        </PieChart>
      </ResponsiveContainer>
    </ChartCard>
  )
}

export function CoverageChart({ analytics, title = 'Coverage at a glance', subtitle, skip = [] }) {
  const items = [
    ['households', 'Households', analytics?.households],
    ['members', 'People', analytics?.members],
    ['deworming', 'Deworming', analytics?.deworming_eligible],
    ['vitamin_a', 'Vitamin A', analytics?.vitamin_a_eligible],
    ['wra', 'WRA', analytics?.wra],
    ['family_planning', 'Family Planning', analytics?.family_planning],
  ]
  const data = items
    .filter(([key]) => !skip.includes(key))
    .map(([, name, value]) => ({ name, value: value ?? 0 }))
  return (
    <BarChartCard
      title={title}
      subtitle={subtitle || 'Official records for the selected calendar year'}
      data={data}
      bars={[{ key: 'value', label: 'Count', color: CHART_COLORS[0] }]}
    />
  )
}
