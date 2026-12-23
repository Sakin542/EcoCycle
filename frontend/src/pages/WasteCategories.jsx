import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { isDemoMode, listWasteCategories } from '../api'
import { FormError, inputClass } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import DIcon from '../components/dashboard/DashIcons'
import { CategoryBadge } from '../components/waste/CategoryIcon'
import { BIODEGRADABLE, biodegradableChip, RECYCLABLE, recyclableChip } from '../components/waste/catalogue'

const SORTS = [
  ['sort_order', 'Suggested order'],
  ['name', 'Name A–Z'],
  ['-name', 'Name Z–A'],
  ['-items_count', 'Most items'],
  ['-points_per_unit', 'Most reward points'],
]

const PER_PAGE = 12

/** Debounces a value so typing in the search box doesn't send a request per key. */
function useDebounced(value, ms = 300) {
  const [debounced, setDebounced] = useState(value)
  useEffect(() => {
    const t = setTimeout(() => setDebounced(value), ms)
    return () => clearTimeout(t)
  }, [value, ms])
  return debounced
}

export function Chip({ chip }) {
  if (!chip) return null
  const [label, tone] = chip
  return <span className={`rounded-full px-2.5 py-1 text-[11px] font-semibold ${tone}`}>{label}</span>
}

function CategoryCard({ category }) {
  return (
    <li>
      <Link
        to={`/dashboard/waste-categories/${category.slug}`}
        className={`${panel} group flex h-full flex-col p-5 transition hover:-translate-y-0.5 hover:ring-forest/30 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-leaf/30`}
      >
        <div className="flex items-start gap-4">
          <CategoryBadge category={category} />
          <div className="min-w-0 flex-1">
            <h2 className="font-serif text-2xl leading-tight text-forest">{category.name}</h2>
            <p className="mt-0.5 text-xs text-ink/55">
              {category.items_count} {category.items_count === 1 ? 'item' : 'items'}
            </p>
          </div>
        </div>
        <p className="mt-3 line-clamp-3 flex-1 text-sm leading-relaxed text-ink/75">{category.description}</p>
        <div className="mt-4 flex flex-wrap items-center gap-1.5">
          <Chip chip={recyclableChip[category.recyclable]} />
          <Chip chip={biodegradableChip[category.biodegradable]} />
          {category.safety_notice && <Chip chip={['Handle with care', 'bg-[#F8E5CF] text-[#8A4B0F]']} />}
          <span className="ml-auto text-xs font-semibold text-forest opacity-0 transition group-hover:opacity-100 group-focus-visible:opacity-100">
            View guide
          </span>
        </div>
      </Link>
    </li>
  )
}

export default function WasteCategories() {
  const [search, setSearch] = useState('')
  const [recyclable, setRecyclable] = useState('')
  const [biodegradable, setBiodegradable] = useState('')
  const [sort, setSort] = useState('sort_order')
  const [page, setPage] = useState(1)
  const [result, setResult] = useState(null)
  const [error, setError] = useState('')
  const term = useDebounced(search.trim())

  useEffect(() => setPage(1), [term, recyclable, biodegradable, sort])

  useEffect(() => {
    if (isDemoMode) return
    let stale = false
    listWasteCategories({ search: term, recyclable, biodegradable, sort, page, per_page: PER_PAGE })
      .then((r) => !stale && (setResult(r), setError('')))
      .catch((e) => !stale && setError(e.message))
    return () => {
      stale = true
    }
  }, [term, recyclable, biodegradable, sort, page])

  const categories = result?.data
  const pagination = result?.meta?.pagination
  const filtered = term || recyclable || biodegradable
  const select = `${inputClass()} sm:w-auto`

  const reset = () => {
    setSearch('')
    setRecyclable('')
    setBiodegradable('')
  }

  return (
    <DashboardShell active="Waste Categories">
      <div className="mb-6">
        <h1 className="font-serif text-4xl text-forest">Waste categories</h1>
        <p className="mt-1 max-w-2xl text-sm text-ink/70">
          What goes where, and how to hand it over. Sorting at home keeps recyclables clean and hazardous waste out of the bin.
        </p>
      </div>

      <div className={`${panel} mb-5 flex flex-col gap-3 p-4 sm:flex-row sm:flex-wrap sm:items-center`} role="search">
        <div className="relative flex-1 sm:min-w-[240px]">
          <DIcon name="search" className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ink/40" />
          <label htmlFor="category-search" className="sr-only">
            Search categories and items
          </label>
          <input
            id="category-search"
            type="search"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search categories or items, e.g. batteries"
            className={`${inputClass()} pl-9`}
          />
        </div>
        <label className="sr-only" htmlFor="filter-recyclable">
          Recyclability
        </label>
        <select id="filter-recyclable" value={recyclable} onChange={(e) => setRecyclable(e.target.value)} className={select}>
          <option value="">Any recyclability</option>
          <option value="any">Recyclable in some way</option>
          {RECYCLABLE.map(([v, l]) => (
            <option key={v} value={v}>
              {l}
            </option>
          ))}
        </select>
        <label className="sr-only" htmlFor="filter-biodegradable">
          Biodegradability
        </label>
        <select id="filter-biodegradable" value={biodegradable} onChange={(e) => setBiodegradable(e.target.value)} className={select}>
          <option value="">Any biodegradability</option>
          {BIODEGRADABLE.map(([v, l]) => (
            <option key={v} value={v}>
              {l}
            </option>
          ))}
        </select>
        <label className="sr-only" htmlFor="sort">
          Sort by
        </label>
        <select id="sort" value={sort} onChange={(e) => setSort(e.target.value)} className={select}>
          {SORTS.map(([v, l]) => (
            <option key={v} value={v}>
              {l}
            </option>
          ))}
        </select>
      </div>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>
          The waste guide needs the EcoCycle API. Set <code className="rounded bg-ink/[0.06] px-1">VITE_API_URL</code> in{' '}
          <code className="rounded bg-ink/[0.06] px-1">frontend/.env</code> and restart the dev server.
        </p>
      ) : error ? (
        <FormError message={`We couldn't load the waste categories. ${error}`} />
      ) : !categories ? (
        <ul className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3" aria-busy="true" aria-label="Loading categories">
          {[0, 1, 2, 3, 4, 5].map((i) => (
            <li key={i} className={`${panel} h-[210px] animate-pulse`} />
          ))}
        </ul>
      ) : categories.length === 0 ? (
        <section className={`${panel} mx-auto max-w-lg p-8 text-center`}>
          <h2 className="font-serif text-2xl text-forest">{filtered ? 'Nothing matches' : 'No categories yet'}</h2>
          <p className="mt-2 text-sm text-ink/70">
            {filtered ? 'Try another word, or clear the filters to see every category.' : 'An administrator has not published any waste categories yet.'}
          </p>
          {filtered && (
            <button type="button" onClick={reset} className="btn-outline mt-5 px-5 py-2 text-sm">
              Clear filters
            </button>
          )}
        </section>
      ) : (
        <>
          <ul className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3" aria-label="Waste categories">
            {categories.map((c) => (
              <CategoryCard key={c.id} category={c} />
            ))}
          </ul>
          {pagination?.last_page > 1 && <Pager pagination={pagination} onPage={setPage} />}
        </>
      )}
    </DashboardShell>
  )
}

export function Pager({ pagination, onPage }) {
  const { current_page: page, last_page: last, from, to, total } = pagination
  return (
    <nav className="mt-5 flex items-center justify-between gap-3 text-sm" aria-label="Pages">
      <span className="text-ink/60">
        {from}–{to} of {total}
      </span>
      <div className="flex gap-2">
        <button
          type="button"
          onClick={() => onPage(page - 1)}
          disabled={page <= 1}
          className="btn-outline px-4 py-1.5 text-xs disabled:pointer-events-none disabled:opacity-40"
        >
          Previous
        </button>
        <button
          type="button"
          onClick={() => onPage(page + 1)}
          disabled={page >= last}
          className="btn-outline px-4 py-1.5 text-xs disabled:pointer-events-none disabled:opacity-40"
        >
          Next
        </button>
      </div>
    </nav>
  )
}
