import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Users } from 'lucide-react'
import api from '../../services/api'
import { PageHeader, Badge, Button } from '../../components/ui/ui'
import { DataTable } from '../../components/tables/DataTable'
import { Modal, Field } from '../../components/modals/Modal'
import { useModal } from '../../components/modals/useModal'
import { RelationshipField } from '../../components/forms/RelationshipField'
import { inputCls } from '../../lib/form'
import { queueOp } from '../../services/db'
import { shouldQueueOffline } from '../../lib/net'
import { useToast } from '../../components/ui/Toaster'

const EMPTY = { family_id: '', first_name: '', middle_name: '', last_name: '', birth_date: '', sex: 'Female', relationship: '', civil_status: 'Single', philhealth_id: '' }

// BHW field collection: members are created here or inside a household
// (Households page → household → family → + Family Member).
export function MembersPage() {
  const qc = useQueryClient()
  const toast = useToast()
  const m = useModal()
  const [search, setSearch] = useState('')
  const [form, setForm] = useState(EMPTY)
  const { data, isLoading } = useQuery({
    queryKey: ['members', search],
    queryFn: async () => (await api.get('/members', { params: { search: search || undefined } })).data,
  })
  const { data: families } = useQuery({ queryKey: ['families-all'], queryFn: async () => (await api.get('/families', { params: { per_page: 200 } })).data.data })

  const create = useMutation({
    mutationFn: async (payload) => {
      try { return (await api.post('/members', payload)).data }
      catch (e) {
        if (shouldQueueOffline(e)) { await queueOp('member', 'create', payload); return { offline: true } }
        throw e
      }
    },
    onSuccess: (res) => {
      qc.invalidateQueries({ queryKey: ['members'] }); m.close(); setForm(EMPTY)
      if (res?.offline) toast.info('Saved offline — will sync when online.')
      else toast.success('Family member saved.')
    },
    onError: (e) => toast.error(e.response?.data?.message || 'Failed to save family member.'),
  })

  return (
    <div>
      <PageHeader
        title="Family Members"
        subtitle="Single master record per person; services reference family members."
        icon={Users}
        crumbs="Home / Family Members"
        actions={<Button size="sm" onClick={m.openModal}>+ Family Member</Button>}
      />
      <div className="mb-3 flex gap-2">
        <input className={inputCls} style={{ maxWidth: 280 }} placeholder="Search name…" value={search} onChange={(e) => setSearch(e.target.value)} />
      </div>
      <DataTable loading={isLoading} emptyTitle="No family members yet" columns={[
        { key: 'first_name', label: 'First' }, { key: 'last_name', label: 'Last' },
        { key: 'birth_date', label: 'Birth Date' }, { key: 'sex', label: 'Sex' },
        { key: 'family', label: 'Family', render: (r) => r.family?.family_name || r.family_id },
      ]} rows={data?.data || []} />
      <p className="mt-2 text-xs text-slate-400">Eligibility is enforced server-side: Deworming 1–19y, Vitamin A 6–59mo, FP women 10–49. <Badge tone="teal">Birth date required</Badge></p>
      <Modal open={m.open} onClose={m.close} title="New Family Member" actions={<Button onClick={() => create.mutate({ ...form, family_id: +form.family_id })} disabled={create.isPending || !form.family_id}>{create.isPending ? 'Saving…' : 'Save'}</Button>}>
        <div className="space-y-3">
          <Field label="Family">
            <select className={inputCls} value={form.family_id} onChange={(e) => setForm({ ...form, family_id: e.target.value })}>
              <option value="">Select family…</option>
              {(families || []).map((f) => (
                <option key={f.id} value={f.id}>
                  {f.family_name}{f.household ? ` · ${f.household.household_no || f.household.household_name}` : ''}
                </option>
              ))}
            </select>
          </Field>
          <div className="grid grid-cols-3 gap-3">
            <Field label="First name"><input className={inputCls} value={form.first_name} onChange={(e) => setForm({ ...form, first_name: e.target.value })} /></Field>
            <Field label="Middle name"><input className={inputCls} value={form.middle_name} onChange={(e) => setForm({ ...form, middle_name: e.target.value })} /></Field>
            <Field label="Last name"><input className={inputCls} value={form.last_name} onChange={(e) => setForm({ ...form, last_name: e.target.value })} /></Field>
          </div>
          <div className="grid grid-cols-2 gap-3">
            <Field label="Birth date"><input className={inputCls} type="date" value={form.birth_date} onChange={(e) => setForm({ ...form, birth_date: e.target.value })} /></Field>
            <Field label="Sex">
              <select className={inputCls} value={form.sex} onChange={(e) => setForm({ ...form, sex: e.target.value })}>
                <option>Female</option><option>Male</option>
              </select>
            </Field>
          </div>
          <div className="grid grid-cols-2 gap-3">
            <RelationshipField value={form.relationship} onChange={(v) => setForm({ ...form, relationship: v })} />
            <Field label="Civil status">
              <select className={inputCls} value={form.civil_status} onChange={(e) => setForm({ ...form, civil_status: e.target.value })}>
                <option>Single</option><option>Married</option><option>Widowed</option><option>Separated</option><option>Live-in</option>
              </select>
            </Field>
          </div>
          <Field label="PhilHealth ID (optional)"><input className={inputCls} value={form.philhealth_id} onChange={(e) => setForm({ ...form, philhealth_id: e.target.value })} /></Field>
        </div>
      </Modal>
    </div>
  )
}
