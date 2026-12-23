import { useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { getWasteCategory, isDemoMode, listCategoryItems } from '../api'
import { FormError, inputClass } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import DIcon from '../components/dashboard/DashIcons'
import CategoryIcon, { CategoryBadge } from '../components/waste/CategoryIcon'
import { biodegradableChip, formatPrice, lines, recyclableChip } from '../components/waste/catalogue'
import { Chip, Pager } from './WasteCategories'

function Items({ slug }) {
  const [search, setSearch] = useState('')
  const [term, setTerm] = useState('')
  const [page, setPage] = useState(1)
  const [result, setResult] = useState(null)
  const [error, setError] = useState('')

  useEffect(() => {
    const t = setTimeout(() => {
      setTerm(search.trim())
      setPage(1)
    }, 300)
    return () => clearTimeout(t)
  }, [search])

  useEffect(() => {
    let stale = false
    listCategoryItems(slug, { search: term, page, per_page: 10 })
      .then((r) => !stale && (setResult(r), setError('')))
      .catch((e) => !stale && setError(e.message))
    return () => {
      stale = true
    }
  }, [slug, term, page])

  const items = result?.data

  return (
    <section className={`${panel} p-5 sm:p-6`} aria-labelledby="items-title">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h2 id="items-title" className="font-serif text-2xl text-forest">
          Common items
        </h2>
        <div className="relative w-full sm:w-64">
          <DIcon name="search" className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ink/40" />
          <label htmlFor="item-search" className="sr-only">
            Search items
          </label>
          <input
            id="item-search"
            type="search"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search items"
            className={`${inputClass()} pl-9`}
          />
        </div>
      </div>
      <p className="mt-1 text-xs text-ink/55">Prices are guides in taka; the final amount depends on weight and condition at pickup.</p>

      {error ? (
        <div className="mt-4">
          <FormError message={`We couldn't load the items. ${error}`} />
        </div>
      ) : !items ? (
        <div className="mt-4 h-40 animate-pulse rounded-xl bg-ink/[0.04]" aria-busy="true" />
      ) : items.length === 0 ? (
        <p className="mt-4 rounded-xl bg-ink/[0.03] p-4 text-sm text-ink/70">
          {term ? `No items match “${term}”.` : 'No items are listed for this category yet.'}
        </p>
      ) : (
        <>
          <ul className="mt-4 divide-y divide-ink/10">
            {items.map((item) => (
              <li key={item.id} className="flex items-center gap-4 py-3">
                {item.image_url ? (
                  <img src={item.image_url} alt="" className="h-11 w-11 shrink-0 rounded-xl object-cover ring-1 ring-ink/10" loading="lazy" />
                ) : (
                  <span className="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-ink/[0.04] text-ink/40">
                    <DIcon name={item.is_recyclable ? 'recycle' : 'trash'} className="h-5 w-5" />
                  </span>
                )}
                <div className="min-w-0 flex-1">
                  <p className="font-semibold text-ink">{item.name}</p>
                  {item.description && <p className="text-sm text-ink/65">{item.description}</p>}
                </div>
                <p className={`shrink-0 text-right text-sm ${item.estimated_price == null ? 'text-ink/50' : 'font-semibold text-forest'}`}>
                  {formatPrice(item.estimated_price, item.unit)}
                </p>
              </li>
            ))}
          </ul>
          {result.meta?.pagination?.last_page > 1 && <Pager pagination={result.meta.pagination} onPage={setPage} />}
        </>
      )}
    </section>
  )
}

export default function WasteCategoryDetail() {
  const { slug } = useParams()
  const [category, setCategory] = useState(null)
  const [error, setError] = useState(null)

  useEffect(() => {
    if (isDemoMode) return
    setCategory(null)
    setError(null)
    getWasteCategory(slug)
      .then(setCategory)
      .catch((e) => setError(e))
  }, [slug])

  const steps = lines(category?.disposal_guidance)

  return (
    <DashboardShell active="Waste Categories">
      <Link to="/dashboard/waste-categories" className="mb-4 inline-flex items-center gap-1.5 text-sm font-semibold text-forest hover:underline">
        <DIcon name="chevron" className="h-4 w-4 rotate-90" />
        All categories
      </Link>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>The waste guide needs the EcoCycle API.</p>
      ) : error ? (
        error.status === 404 ? (
          <section className={`${panel} mx-auto max-w-lg p-8 text-center`}>
            <h1 className="font-serif text-3xl text-forest">Category not found</h1>
            <p className="mt-2 text-sm text-ink/70">It may have been renamed or retired. Browse the current categories instead.</p>
            <Link to="/dashboard/waste-categories" className="btn-primary mt-6 px-6 py-2.5 text-sm">
              See all categories
            </Link>
          </section>
        ) : (
          <FormError message={`We couldn't load this category. ${error.message}`} />
        )
      ) : !category ? (
        <div className="space-y-4" aria-busy="true" aria-label="Loading category">
          <div className={`${panel} h-[180px] animate-pulse`} />
          <div className={`${panel} h-[300px] animate-pulse`} />
        </div>
      ) : (
        <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_340px]">
          <div className="space-y-5">
            <header className={`${panel} p-5 sm:p-6`}>
              <div className="flex flex-col gap-5 sm:flex-row sm:items-start">
                <CategoryBadge category={category} size="h-20 w-20" iconSize="h-10 w-10" rounded="rounded-3xl" />
                <div className="min-w-0 flex-1">
                  <h1 className="font-serif text-4xl leading-tight text-forest">{category.name}</h1>
                  <p className="mt-2 max-w-2xl leading-relaxed text-ink/75">{category.description}</p>
                  <div className="mt-3 flex flex-wrap gap-1.5">
                    <Chip chip={recyclableChip[category.recyclable]} />
                    <Chip chip={biodegradableChip[category.biodegradable]} />
                  </div>
                </div>
              </div>
            </header>

            {category.safety_notice && (
              <section className="flex gap-3 rounded-2xl bg-[#FCEFD9] p-5 text-[#6E3B08] ring-1 ring-[#E9A23B]/40" role="note" aria-labelledby="safety-title">
                <CategoryIcon name="triangle-alert" className="mt-0.5 h-5 w-5 shrink-0" />
                <div>
                  <h2 id="safety-title" className="font-semibold">
                    Safety first
                  </h2>
                  <p className="mt-1 text-sm leading-relaxed">{category.safety_notice}</p>
                </div>
              </section>
            )}

            {steps.length > 0 && (
              <section className={`${panel} p-5 sm:p-6`} aria-labelledby="dispose-title">
                <h2 id="dispose-title" className="font-serif text-2xl text-forest">
                  How to hand it over
                </h2>
                <ol className="mt-4 space-y-3">
                  {steps.map((step, i) => (
                    <li key={i} className="flex gap-3 text-sm leading-relaxed text-ink/80">
                      <span className="grid h-6 w-6 shrink-0 place-items-center rounded-full bg-sage-100 text-xs font-bold text-forest">{i + 1}</span>
                      {step}
                    </li>
                  ))}
                </ol>
              </section>
            )}

            <Items slug={category.slug} />
          </div>

          <aside className="space-y-5 lg:sticky lg:top-[96px] lg:self-start">
            <section className={`${panel} p-5`}>
              <h2 className="font-serif text-xl text-forest">Report this waste</h2>
              <p className="mt-1 text-sm text-ink/70">Seen {category.name.toLowerCase()} waste dumped or overflowing? Let the collection team know.</p>
              {/* Waste reporting arrives in STEP 08; the button shows where it will live. */}
              <button
                type="button"
                disabled
                className="btn-primary mt-4 w-full py-2.5 text-sm disabled:cursor-not-allowed disabled:opacity-60"
                aria-describedby="report-soon"
              >
                Create waste report
              </button>
              <p id="report-soon" className="mt-2 text-center text-xs text-ink/55">
                Waste reporting is coming soon.
              </p>
            </section>

            {category.recycling_info && (
              <section className={`${panel} p-5`}>
                <h2 className="font-serif text-xl text-forest">What happens next</h2>
                <p className="mt-2 text-sm leading-relaxed text-ink/75">{category.recycling_info}</p>
              </section>
            )}

            <section className={`${panel} p-5`}>
              <dl className="grid grid-cols-2 gap-4 text-sm">
                <div>
                  <dt className="text-xs text-ink/55">Reward points</dt>
                  <dd className="mt-0.5 font-semibold text-ink">
                    {category.points_per_unit > 0 ? `${category.points_per_unit} per ${category.unit === 'item' ? 'item' : category.unit}` : 'None'}
                  </dd>
                </div>
                <div>
                  <dt className="text-xs text-ink/55">Items listed</dt>
                  <dd className="mt-0.5 font-semibold text-ink">{category.items_count}</dd>
                </div>
              </dl>
            </section>
          </aside>
        </div>
      )}
    </DashboardShell>
  )
}
