import { useCallback, useEffect, useRef, useState } from 'react'
import { adminArchiveItem, adminCreateItem, adminListItems, adminRestoreItem, adminSetItemStatus, adminUpdateItem } from '../../api'
import { Field, FormError, inputClass } from '../AuthLayout'
import DIcon from '../dashboard/DashIcons'
import { useToast } from '../ui/Toast'
import { formatPrice, UNITS } from './catalogue'

const emptyItem = { name: '', slug: '', description: '', unit: 'kg', estimated_price: '', is_recyclable: true, status: 'active' }

function ItemForm({ category, item, onCancel, onSaved }) {
  const [form, setForm] = useState(() =>
    item
      ? { ...emptyItem, ...item, slug: item.slug ?? '', description: item.description ?? '', estimated_price: item.estimated_price ?? '' }
      : { ...emptyItem, unit: category.unit },
  )
  const [image, setImage] = useState(null)
  const [errors, setErrors] = useState({})
  const [formError, setFormError] = useState('')
  const [busy, setBusy] = useState(false)
  const set = (key) => (e) => setForm((f) => ({ ...f, [key]: e.target.type === 'checkbox' ? e.target.checked : e.target.value }))

  const submit = async (e) => {
    e.preventDefault()
    const fields = {
      waste_category_id: category.id,
      name: form.name,
      slug: form.slug.trim() || undefined,
      description: form.description.trim() || null,
      unit: form.unit,
      estimated_price: form.estimated_price === '' ? null : Number(form.estimated_price),
      is_recyclable: form.is_recyclable,
      status: form.status,
    }
    setBusy(true)
    setErrors({})
    setFormError('')
    try {
      const saved = item ? await adminUpdateItem(item.id, fields, { image }) : await adminCreateItem(fields, { image })
      onSaved(saved, !item)
    } catch (err) {
      setErrors(err.fields || {})
      setFormError(err.fields && Object.keys(err.fields).length ? 'Please fix the highlighted fields.' : err.message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit} noValidate className="space-y-4 rounded-2xl bg-white/70 p-4 ring-1 ring-forest/20">
      <h3 className="font-semibold text-forest">{item ? `Edit ${item.name}` : 'Add an item'}</h3>
      <FormError message={formError} />
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <Field label="Name" id="item-name" error={errors.name}>
          <input id="item-name" value={form.name} onChange={set('name')} maxLength={120} className={inputClass(errors.name)} />
        </Field>
        <Field label="Slug" id="item-slug" error={errors.slug} hint="Optional; made from the name.">
          <input id="item-slug" value={form.slug} onChange={set('slug')} maxLength={140} className={inputClass(errors.slug)} />
        </Field>
        <Field label="Guide price (Tk)" id="item-price" error={errors.estimated_price} hint="Leave blank if it isn't bought.">
          <input
            id="item-price"
            type="number"
            min="0"
            step="0.01"
            value={form.estimated_price}
            onChange={set('estimated_price')}
            className={inputClass(errors.estimated_price)}
          />
        </Field>
        <Field label="Per" id="item-unit" error={errors.unit}>
          <select id="item-unit" value={form.unit} onChange={set('unit')} className={inputClass(errors.unit)}>
            {UNITS.map(([v, l]) => (
              <option key={v} value={v}>
                {l}
              </option>
            ))}
          </select>
        </Field>
      </div>
      <Field label="Description" id="item-description" error={errors.description}>
        <input id="item-description" value={form.description} onChange={set('description')} maxLength={1000} className={inputClass(errors.description)} />
      </Field>
      <div className="flex flex-wrap items-center gap-x-6 gap-y-3 text-sm">
        <label className="flex items-center gap-2">
          <input type="checkbox" checked={form.is_recyclable} onChange={set('is_recyclable')} className="h-4 w-4 rounded accent-forest" />
          Recyclable
        </label>
        <label className="flex items-center gap-2">
          <input
            type="checkbox"
            checked={form.status === 'active'}
            onChange={(e) => setForm((f) => ({ ...f, status: e.target.checked ? 'active' : 'inactive' }))}
            className="h-4 w-4 rounded accent-forest"
          />
          Shown to residents
        </label>
        <label className="flex items-center gap-2">
          <span className="text-ink/70">Image</span>
          <input
            type="file"
            accept="image/jpeg,image/png,image/webp"
            onChange={(e) => setImage(e.target.files?.[0] ?? null)}
            className="max-w-[200px] text-xs file:mr-2 file:rounded-full file:border-0 file:bg-sage-100 file:px-3 file:py-1 file:text-xs file:font-semibold file:text-forest"
          />
        </label>
      </div>
      {errors.image && <p className="text-xs font-medium text-red-700">{errors.image}</p>}
      <div className="flex justify-end gap-2">
        <button type="button" onClick={onCancel} disabled={busy} className="btn-outline px-4 py-2 text-xs">
          Cancel
        </button>
        <button type="submit" disabled={busy} className="btn-primary px-5 py-2 text-xs disabled:opacity-70">
          {busy ? 'Saving…' : item ? 'Save item' : 'Add item'}
        </button>
      </div>
    </form>
  )
}

/** Drawer listing one category's items (all statuses) with add, edit, show/hide, archive and restore. */
export default function ItemsManager({ category, onClose, onChanged }) {
  const dialog = useRef(null)
  const toast = useToast()
  const [items, setItems] = useState(null)
  const [error, setError] = useState('')
  const [search, setSearch] = useState('')
  const [showArchived, setShowArchived] = useState(false)
  const [editing, setEditing] = useState(undefined) // undefined: none, null: new, object: edit
  const [busyId, setBusyId] = useState(null)
  const open = !!category

  useEffect(() => {
    const d = dialog.current
    if (!d) return
    if (open && !d.open) d.showModal()
    if (!open && d.open) d.close()
    if (open) {
      setEditing(undefined)
      setSearch('')
      setShowArchived(false)
    }
  }, [open])

  const load = useCallback(async () => {
    if (!category) return
    try {
      const { data } = await adminListItems({
        waste_category_id: category.id,
        status: showArchived ? 'archived' : undefined,
        search: search.trim(),
        per_page: 100,
      })
      setItems(data)
      setError('')
    } catch (err) {
      setError(err.message)
    }
  }, [category, showArchived, search])

  useEffect(() => {
    setItems(null)
  }, [category, showArchived])

  useEffect(() => {
    const t = setTimeout(load, 250)
    return () => clearTimeout(t)
  }, [load])

  const act = async (item, fn, message) => {
    setBusyId(item.id)
    try {
      await fn()
      toast(message)
      await load()
      onChanged()
    } catch (err) {
      toast(err.message, 'error')
    } finally {
      setBusyId(null)
    }
  }

  const saved = async (item, isNew) => {
    setEditing(undefined)
    toast(isNew ? `${item.name} added` : `${item.name} saved`)
    await load()
    onChanged()
  }

  return (
    <dialog
      ref={dialog}
      onCancel={(e) => {
        e.preventDefault()
        onClose()
      }}
      className="m-0 ml-auto h-full max-h-none w-full max-w-[680px] bg-[#FBFAF5] p-0 text-ink shadow-2xl backdrop:bg-ink/40 backdrop:backdrop-blur-sm"
      aria-labelledby="items-manager-title"
    >
      {category && (
        <div className="flex h-full flex-col">
          <header className="flex items-center justify-between border-b border-ink/10 px-6 py-4">
            <div>
              <h2 id="items-manager-title" className="font-serif text-2xl text-forest">
                {category.name} items
              </h2>
              <p className="text-xs text-ink/55">Inactive items stay listed here but are hidden from residents.</p>
            </div>
            <button
              type="button"
              onClick={onClose}
              className="rounded-lg p-2 text-2xl leading-none text-ink/60 hover:bg-sage-100 hover:text-forest"
              aria-label="Close"
            >
              ×
            </button>
          </header>

          <div className="flex-1 space-y-4 overflow-y-auto px-6 py-5">
            <div className="flex flex-wrap items-center gap-3">
              <div className="relative min-w-[200px] flex-1">
                <DIcon name="search" className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ink/40" />
                <label htmlFor="manage-item-search" className="sr-only">
                  Search items
                </label>
                <input
                  id="manage-item-search"
                  type="search"
                  value={search}
                  onChange={(e) => setSearch(e.target.value)}
                  placeholder="Search items"
                  className={`${inputClass()} pl-9`}
                />
              </div>
              <label className="flex items-center gap-2 text-sm text-ink/75">
                <input type="checkbox" checked={showArchived} onChange={(e) => setShowArchived(e.target.checked)} className="h-4 w-4 rounded accent-forest" />
                Archived only
              </label>
              {!showArchived && editing === undefined && !category.archived_at && (
                <button type="button" onClick={() => setEditing(null)} className="btn-primary px-4 py-2 text-xs">
                  Add item
                </button>
              )}
            </div>

            {editing !== undefined && (
              <ItemForm key={editing?.id ?? 'new'} category={category} item={editing} onCancel={() => setEditing(undefined)} onSaved={saved} />
            )}

            {error ? (
              <FormError message={`We couldn't load the items. ${error}`} />
            ) : !items ? (
              <div className="h-40 animate-pulse rounded-xl bg-ink/[0.04]" aria-busy="true" />
            ) : items.length === 0 ? (
              <p className="rounded-xl bg-ink/[0.03] p-4 text-sm text-ink/70">
                {showArchived ? 'No archived items.' : search ? 'No items match.' : 'No items yet. Add the first one.'}
              </p>
            ) : (
              <ul className="divide-y divide-ink/10 rounded-2xl bg-white/60 ring-1 ring-ink/[0.06]">
                {items.map((item) => (
                  <li key={item.id} className="flex flex-wrap items-center gap-3 px-4 py-3">
                    <div className="min-w-0 flex-1">
                      <p className="flex flex-wrap items-center gap-2 font-semibold text-ink">
                        {item.name}
                        {item.status === 'inactive' && !item.archived_at && (
                          <span className="rounded-full bg-ink/[0.06] px-2 py-0.5 text-[11px] font-medium text-ink/65">Hidden</span>
                        )}
                        {!item.is_recyclable && (
                          <span className="rounded-full bg-ink/[0.06] px-2 py-0.5 text-[11px] font-medium text-ink/65">Not recyclable</span>
                        )}
                      </p>
                      <p className="text-xs text-ink/55">
                        {formatPrice(item.estimated_price, item.unit)} · {item.slug}
                      </p>
                    </div>
                    <div className="flex gap-1 text-xs font-semibold">
                      {item.archived_at ? (
                        <button
                          type="button"
                          disabled={busyId === item.id}
                          onClick={() => act(item, () => adminRestoreItem(item.id), `${item.name} restored`)}
                          className="rounded-lg px-2.5 py-1.5 text-forest hover:bg-sage-100 disabled:opacity-50"
                        >
                          Restore
                        </button>
                      ) : (
                        <>
                          <button type="button" onClick={() => setEditing(item)} className="rounded-lg px-2.5 py-1.5 text-forest hover:bg-sage-100">
                            Edit
                          </button>
                          <button
                            type="button"
                            disabled={busyId === item.id}
                            onClick={() =>
                              act(
                                item,
                                () => adminSetItemStatus(item.id, item.status === 'active' ? 'inactive' : 'active'),
                                item.status === 'active' ? `${item.name} hidden` : `${item.name} shown`,
                              )
                            }
                            className="rounded-lg px-2.5 py-1.5 text-forest hover:bg-sage-100 disabled:opacity-50"
                          >
                            {item.status === 'active' ? 'Hide' : 'Show'}
                          </button>
                          <button
                            type="button"
                            disabled={busyId === item.id}
                            onClick={() => act(item, () => adminArchiveItem(item.id), `${item.name} archived`)}
                            className="rounded-lg px-2.5 py-1.5 text-red-700 hover:bg-red-50 disabled:opacity-50"
                          >
                            Archive
                          </button>
                        </>
                      )}
                    </div>
                  </li>
                ))}
              </ul>
            )}
          </div>
        </div>
      )}
    </dialog>
  )
}
