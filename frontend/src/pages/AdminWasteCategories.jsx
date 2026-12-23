import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { adminArchiveCategory, adminListCategories, adminRestoreCategory, adminSetCategoryStatus, isDemoMode } from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import DIcon from '../components/dashboard/DashIcons'
import ConfirmDialog from '../components/ui/ConfirmDialog'
import { useToast } from '../components/ui/Toast'
import CategoryForm from '../components/waste/CategoryForm'
import { CategoryBadge } from '../components/waste/CategoryIcon'
import ItemsManager from '../components/waste/ItemsManager'
import { hasPermission, MANAGE_PERMISSION, recyclableChip } from '../components/waste/catalogue'
import { Chip, Pager } from './WasteCategories'

const STATUS_TABS = [
  ['', 'Current'],
  ['active', 'Active'],
  ['inactive', 'Inactive'],
  ['archived', 'Archived'],
]

function StatusPill({ category }) {
  if (category.archived_at) return <span className="rounded-full bg-ink/[0.08] px-2.5 py-1 text-[11px] font-semibold text-ink/70">Archived</span>
  return category.status === 'active' ? (
    <span className="rounded-full bg-forest px-2.5 py-1 text-[11px] font-semibold text-white">Active</span>
  ) : (
    <span className="rounded-full bg-[#F8E5CF] px-2.5 py-1 text-[11px] font-semibold text-[#8A4B0F]">Inactive</span>
  )
}

export default function AdminWasteCategories() {
  const { user } = useAuth()
  const toast = useToast()
  const canManage = hasPermission(user, MANAGE_PERMISSION)
  const [search, setSearch] = useState('')
  const [term, setTerm] = useState('')
  const [status, setStatus] = useState('')
  const [page, setPage] = useState(1)
  const [result, setResult] = useState(null)
  const [error, setError] = useState('')
  const [editing, setEditing] = useState(undefined) // undefined: closed, null: new, object: edit
  const [managingItems, setManagingItems] = useState(null)
  const [archiving, setArchiving] = useState(null)
  const [busyId, setBusyId] = useState(null)

  useEffect(() => {
    const t = setTimeout(() => {
      setTerm(search.trim())
      setPage(1)
    }, 300)
    return () => clearTimeout(t)
  }, [search])

  const load = useCallback(async () => {
    try {
      setResult(await adminListCategories({ search: term, status, page, per_page: 15 }))
      setError('')
    } catch (err) {
      setError(err.message)
    }
  }, [term, status, page])

  useEffect(() => {
    if (!isDemoMode && canManage) load()
  }, [load, canManage])

  const run = async (category, fn, message) => {
    setBusyId(category.id)
    try {
      await fn()
      toast(message)
      await load()
    } catch (err) {
      toast(err.message, 'error')
    } finally {
      setBusyId(null)
    }
  }

  const saved = async (category, isNew) => {
    setEditing(undefined)
    toast(isNew ? `${category.name} created` : `${category.name} saved`)
    await load()
  }

  const confirmArchive = async () => {
    const category = archiving
    setBusyId(category.id)
    try {
      const { meta } = await adminArchiveCategory(category.id)
      const kept = meta?.history?.total ?? 0
      toast(kept ? `${category.name} archived. ${kept} past records still point to it.` : `${category.name} archived`)
      setArchiving(null)
      await load()
    } catch (err) {
      toast(err.message, 'error')
      setArchiving(null)
    } finally {
      setBusyId(null)
    }
  }

  if (!canManage) {
    return (
      <DashboardShell active="Manage Categories">
        <section className={`${panel} mx-auto max-w-lg p-8 text-center`}>
          <h1 className="font-serif text-3xl text-forest">Administrators only</h1>
          <p className="mt-2 text-sm text-ink/70">Managing waste categories needs the waste category permission. You can still browse the waste guide.</p>
          <Link to="/dashboard/waste-categories" className="btn-primary mt-6 px-6 py-2.5 text-sm">
            Open the waste guide
          </Link>
        </section>
      </DashboardShell>
    )
  }

  const categories = result?.data

  return (
    <DashboardShell active="Manage Categories">
      <div className="mb-6 flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 className="font-serif text-4xl text-forest">Manage waste categories</h1>
          <p className="mt-1 max-w-2xl text-sm text-ink/70">
            Inactive categories are hidden from residents. Archiving keeps every past report and transaction intact, and can be undone.
          </p>
        </div>
        <button type="button" onClick={() => setEditing(null)} className="btn-primary px-5 py-2.5 text-sm">
          New category
        </button>
      </div>

      <div className={`${panel} mb-5 flex flex-col gap-3 p-4 sm:flex-row sm:items-center`}>
        <div className="relative flex-1">
          <DIcon name="search" className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ink/40" />
          <label htmlFor="admin-category-search" className="sr-only">
            Search categories
          </label>
          <input
            id="admin-category-search"
            type="search"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search by name, description or item"
            className={`${inputClass()} pl-9`}
          />
        </div>
        <div className="flex gap-1 rounded-full bg-ink/[0.04] p-1" role="tablist" aria-label="Filter by status">
          {STATUS_TABS.map(([value, label]) => (
            <button
              key={label}
              type="button"
              role="tab"
              aria-selected={status === value}
              onClick={() => {
                setStatus(value)
                setPage(1)
              }}
              className={`rounded-full px-3.5 py-1.5 text-xs font-semibold transition ${status === value ? 'bg-forest text-white shadow' : 'text-ink/70 hover:text-forest'}`}
            >
              {label}
            </button>
          ))}
        </div>
      </div>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Managing categories needs the EcoCycle API.</p>
      ) : error ? (
        <FormError message={`We couldn't load the categories. ${error}`} />
      ) : !categories ? (
        <div className={`${panel} h-[420px] animate-pulse`} aria-busy="true" aria-label="Loading categories" />
      ) : categories.length === 0 ? (
        <section className={`${panel} p-8 text-center`}>
          <h2 className="font-serif text-2xl text-forest">{term || status ? 'No categories match' : 'No categories yet'}</h2>
          <p className="mt-2 text-sm text-ink/70">{term || status ? 'Try another search or status.' : 'Create the first category to start the waste guide.'}</p>
        </section>
      ) : (
        <>
          <div className={`${panel} overflow-x-auto`}>
            <table className="w-full min-w-[760px] text-left text-sm">
              <thead className="border-b border-ink/10 text-xs text-ink/55">
                <tr>
                  <th scope="col" className="px-5 py-3 font-semibold">
                    Category
                  </th>
                  <th scope="col" className="px-3 py-3 font-semibold">
                    Recycling
                  </th>
                  <th scope="col" className="px-3 py-3 font-semibold">
                    Items
                  </th>
                  <th scope="col" className="px-3 py-3 font-semibold">
                    Status
                  </th>
                  <th scope="col" className="px-5 py-3 text-right font-semibold">
                    <span className="sr-only">Actions</span>
                  </th>
                </tr>
              </thead>
              <tbody className="divide-y divide-ink/[0.07]">
                {categories.map((c) => (
                  <tr key={c.id} className={c.archived_at ? 'bg-ink/[0.02] text-ink/60' : undefined}>
                    <td className="px-5 py-3">
                      <div className="flex items-center gap-3">
                        <CategoryBadge category={c} size="h-10 w-10" iconSize="h-5 w-5" rounded="rounded-xl" />
                        <div className="min-w-0">
                          <p className="font-semibold text-ink">{c.name}</p>
                          <p className="text-xs text-ink/55">/{c.slug}</p>
                        </div>
                      </div>
                    </td>
                    <td className="px-3 py-3">
                      <Chip chip={recyclableChip[c.recyclable]} />
                    </td>
                    <td className="px-3 py-3 tabular-nums">
                      {c.active_items_count}
                      {c.items_count !== c.active_items_count && <span className="text-ink/50"> of {c.items_count}</span>}
                    </td>
                    <td className="px-3 py-3">
                      <StatusPill category={c} />
                    </td>
                    <td className="px-5 py-3">
                      <div className="flex justify-end gap-1 text-xs font-semibold">
                        {c.archived_at ? (
                          <button
                            type="button"
                            disabled={busyId === c.id}
                            onClick={() => run(c, () => adminRestoreCategory(c.id), `${c.name} restored as inactive`)}
                            className="rounded-lg px-2.5 py-1.5 text-forest hover:bg-sage-100 disabled:opacity-50"
                          >
                            Restore
                          </button>
                        ) : (
                          <>
                            <button type="button" onClick={() => setEditing(c)} className="rounded-lg px-2.5 py-1.5 text-forest hover:bg-sage-100">
                              Edit
                            </button>
                            <button type="button" onClick={() => setManagingItems(c)} className="rounded-lg px-2.5 py-1.5 text-forest hover:bg-sage-100">
                              Items
                            </button>
                            <button
                              type="button"
                              disabled={busyId === c.id}
                              onClick={() =>
                                run(
                                  c,
                                  () => adminSetCategoryStatus(c.id, c.status === 'active' ? 'inactive' : 'active'),
                                  c.status === 'active' ? `${c.name} deactivated` : `${c.name} activated`,
                                )
                              }
                              className="rounded-lg px-2.5 py-1.5 text-forest hover:bg-sage-100 disabled:opacity-50"
                            >
                              {c.status === 'active' ? 'Deactivate' : 'Activate'}
                            </button>
                            <button type="button" onClick={() => setArchiving(c)} className="rounded-lg px-2.5 py-1.5 text-red-700 hover:bg-red-50">
                              Archive
                            </button>
                          </>
                        )}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          {result.meta?.pagination?.last_page > 1 && <Pager pagination={result.meta.pagination} onPage={setPage} />}
        </>
      )}

      <CategoryForm open={editing !== undefined} category={editing ?? null} onClose={() => setEditing(undefined)} onSaved={saved} />
      <ItemsManager category={managingItems} onClose={() => setManagingItems(null)} onChanged={load} />

      <ConfirmDialog
        open={!!archiving}
        title={`Archive ${archiving?.name ?? 'category'}?`}
        confirmLabel="Archive category"
        danger
        busy={busyId === archiving?.id}
        onConfirm={confirmArchive}
        onCancel={() => setArchiving(null)}
      >
        It disappears from the waste guide and can't take new items. Past waste reports, smart bins and transactions keep their category. You can restore it
        from the Archived tab.
      </ConfirmDialog>
    </DashboardShell>
  )
}
