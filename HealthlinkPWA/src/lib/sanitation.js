export const SANITATION_FIELDS = [
  { slug: 'vegetable-garden', label: 'Vegetable Garden' },
  { slug: 'herbal-garden', label: 'Herbal Garden' },
  { slug: 'flower-garden', label: 'Flower Garden' },
  { slug: 'blind-drainage', label: 'Blind Drainage' },
  { slug: 'compost', label: 'Compost Pit' },
  { slug: 'trash-can', label: 'Trash Can' },
  { slug: 'sanitary-toilet', label: 'Sanitary Toilet' },
  { slug: 'iodized-salt', label: 'Iodized Salt' },
]

export const sanitationSlugSet = (types) => new Set(
  (types || [])
    .map((t) => (typeof t === 'string' ? t : t?.slug))
    .filter(Boolean),
)
