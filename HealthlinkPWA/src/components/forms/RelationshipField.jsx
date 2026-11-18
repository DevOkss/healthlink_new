import { useState } from 'react'
import { Field } from '../modals/Modal'
import { inputCls } from '../../lib/form'

const RELATIONSHIPS = [
  'Head', 'Spouse', 'Son', 'Daughter', 'Father', 'Mother',
  'Brother', 'Sister', 'Grandfather', 'Grandmother', 'Grandson', 'Granddaughter',
  'Father-in-law', 'Mother-in-law', 'Son-in-law', 'Daughter-in-law',
  'Brother-in-law', 'Sister-in-law', 'Uncle', 'Aunt', 'Nephew', 'Niece', 'Cousin',
  'Boarder', 'Helper', 'Relative',
]

export function RelationshipField({ value, onChange, label = 'Relationship' }) {
  const custom = !!value && !RELATIONSHIPS.includes(value)
  const [other, setOther] = useState(custom)
  const selected = other ? 'Others' : (RELATIONSHIPS.includes(value) ? value : '')

  return (
    <div className="space-y-3">
      <Field label={label}>
        <select
          className={inputCls}
          value={selected}
          onChange={(e) => {
            const v = e.target.value
            if (v === 'Others') {
              setOther(true)
              if (RELATIONSHIPS.includes(value)) onChange('')
            } else {
              setOther(false)
              onChange(v)
            }
          }}
        >
          <option value="">Select…</option>
          {RELATIONSHIPS.map((r) => <option key={r} value={r}>{r}</option>)}
          <option value="Others">Others</option>
        </select>
      </Field>
      {other && (
        <Field label="Specify relationship">
          <input
            className={inputCls}
            value={custom ? value : ''}
            onChange={(e) => onChange(e.target.value)}
            placeholder="Type the relationship"
          />
        </Field>
      )}
    </div>
  )
}
