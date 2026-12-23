import { useEffect, useRef, useState } from 'react'
import { adminCreateCategory, adminUpdateCategory } from '../../api'
import { Field, FormError, inputClass } from '../AuthLayout'
import CategoryIcon, { CATEGORY_ICONS, iconTone } from './CategoryIcon'
import { BIODEGRADABLE, RECYCLABLE, UNITS } from './catalogue'

const empty = {
  name: '',
  slug: '',
  description: '',
  icon: 'recycle',
  unit: 'kg',
  recyclable: 'yes',
  biodegradable: 'no',
  points_per_unit: '0',
  sort_order: '0',
  status: 'active',
  recycling_info: '',
  disposal_guidance: '',
  safety_notice: '',
}

const fromCategory = (c) => (c ? Object.fromEntries(Object.keys(empty).map((k) => [k, c[k] == null ? '' : String(c[k])])) : empty)

const MAX_IMAGE = 2 * 1024 * 1024

/** Side drawer to create or edit a waste category, including its image. */
export default function CategoryForm({ open, category, onClose, onSaved }) {
  const dialog = useRef(null)
  const fileInput = useRef(null)
  const [form, setForm] = useState(empty)
  const [image, setImage] = useState(null) // File to upload
  const [preview, setPreview] = useState(null)
  const [removeImage, setRemoveImage] = useState(false)
  const [errors, setErrors] = useState({})
  const [formError, setFormError] = useState('')
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    const d = dialog.current
    if (!d) return
    if (open && !d.open) d.showModal()
    if (!open && d.open) d.close()
    if (open) {
      setForm(fromCategory(category))
      setImage(null)
      setRemoveImage(false)
      setErrors({})
      setFormError('')
    }
  }, [open, category])

  useEffect(() => {
    if (!image) return setPreview(null)
    const url = URL.createObjectURL(image)
    setPreview(url)
    return () => URL.revokeObjectURL(url)
  }, [image])

  const set = (key) => (e) => setForm((f) => ({ ...f, [key]: e.target.value }))

  const pickImage = (e) => {
    const file = e.target.files?.[0]
    e.target.value = ''
    if (!file) return
    if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) return setErrors((x) => ({ ...x, image: 'Upload a JPG, PNG or WebP image.' }))
    if (file.size > MAX_IMAGE) return setErrors((x) => ({ ...x, image: 'The image must be 2 MB or smaller.' }))
    setErrors((x) => ({ ...x, image: undefined }))
    setRemoveImage(false)
    setImage(file)
  }

  const submit = async (e) => {
    e.preventDefault()
    const fields = {
      ...form,
      slug: form.slug.trim() || undefined,
      points_per_unit: Number(form.points_per_unit || 0),
      sort_order: Number(form.sort_order || 0),
      description: form.description.trim() || null,
      recycling_info: form.recycling_info.trim() || null,
      disposal_guidance: form.disposal_guidance.trim() || null,
      safety_notice: form.safety_notice.trim() || null,
    }
    setBusy(true)
    setErrors({})
    setFormError('')
    try {
      const saved = category ? await adminUpdateCategory(category.id, fields, { image, removeImage }) : await adminCreateCategory(fields, { image })
      onSaved(saved, !category)
    } catch (err) {
      setErrors(err.fields || {})
      setFormError(err.fields && Object.keys(err.fields).length ? 'Please fix the highlighted fields.' : err.message)
    } finally {
      setBusy(false)
    }
  }

  const currentImage = preview || (!removeImage && category?.image_url)
  const textarea = (error) => `${inputClass(error)} min-h-[88px] resize-y`

  return (
    <dialog
      ref={dialog}
      onCancel={(e) => {
        e.preventDefault()
        if (!busy) onClose()
      }}
      className="m-0 ml-auto h-full max-h-none w-full max-w-[620px] bg-[#FBFAF5] p-0 text-ink shadow-2xl backdrop:bg-ink/40 backdrop:backdrop-blur-sm"
      aria-labelledby="category-form-title"
    >
      <form onSubmit={submit} noValidate className="flex h-full flex-col">
        <header className="flex items-center justify-between border-b border-ink/10 px-6 py-4">
          <h2 id="category-form-title" className="font-serif text-2xl text-forest">
            {category ? `Edit ${category.name}` : 'New waste category'}
          </h2>
          <button
            type="button"
            onClick={onClose}
            disabled={busy}
            className="rounded-lg p-2 text-2xl leading-none text-ink/60 hover:bg-sage-100 hover:text-forest"
            aria-label="Close"
          >
            ×
          </button>
        </header>

        <div className="flex-1 space-y-5 overflow-y-auto px-6 py-5">
          <FormError message={formError} />

          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="Name" id="cat-name" error={errors.name}>
              <input id="cat-name" value={form.name} onChange={set('name')} required maxLength={100} className={inputClass(errors.name)} />
            </Field>
            <Field
              label="Slug"
              id="cat-slug"
              error={errors.slug}
              hint={category ? 'Changing it breaks old links to this category.' : 'Leave blank to make one from the name.'}
            >
              <input id="cat-slug" value={form.slug} onChange={set('slug')} placeholder="e-waste" maxLength={120} className={inputClass(errors.slug)} />
            </Field>
          </div>

          <Field label="Description" id="cat-description" error={errors.description}>
            <textarea id="cat-description" value={form.description} onChange={set('description')} maxLength={1000} className={textarea(errors.description)} />
          </Field>

          <fieldset>
            <legend className="text-sm font-semibold text-ink">Icon</legend>
            <div className="mt-1.5 grid grid-cols-6 gap-2">
              {CATEGORY_ICONS.map(([value, label]) => (
                <label
                  key={value}
                  className={`grid cursor-pointer place-items-center rounded-xl p-2 ring-1 transition has-[:focus-visible]:ring-4 has-[:focus-visible]:ring-leaf/30 ${
                    form.icon === value ? `${iconTone(value)} ring-2 ring-forest` : 'bg-white/70 text-ink/60 ring-ink/10 hover:ring-forest/40'
                  }`}
                  title={label}
                >
                  <input type="radio" name="icon" value={value} checked={form.icon === value} onChange={set('icon')} className="sr-only" />
                  <CategoryIcon name={value} className="h-6 w-6" />
                  <span className="sr-only">{label}</span>
                </label>
              ))}
            </div>
            {errors.icon && <p className="mt-1.5 text-xs font-medium text-red-700">{errors.icon}</p>}
          </fieldset>

          <div>
            <p className="text-sm font-semibold text-ink">Image</p>
            <div className="mt-1.5 flex items-center gap-4">
              {currentImage ? (
                <img src={currentImage} alt="" className="h-20 w-20 rounded-2xl object-cover ring-1 ring-ink/10" />
              ) : (
                <span className={`grid h-20 w-20 place-items-center rounded-2xl ${iconTone(form.icon)}`}>
                  <CategoryIcon name={form.icon} className="h-9 w-9" />
                </span>
              )}
              <div className="flex flex-wrap gap-2">
                <button type="button" onClick={() => fileInput.current?.click()} className="btn-outline px-4 py-2 text-xs">
                  {currentImage ? 'Replace image' : 'Upload image'}
                </button>
                {currentImage && (
                  <button
                    type="button"
                    onClick={() => {
                      setImage(null)
                      setRemoveImage(!!category?.image_url)
                    }}
                    className="rounded-full px-4 py-2 text-xs font-semibold text-red-700 hover:bg-red-50"
                  >
                    Remove
                  </button>
                )}
                <input
                  ref={fileInput}
                  type="file"
                  accept="image/jpeg,image/png,image/webp"
                  onChange={pickImage}
                  className="sr-only"
                  tabIndex={-1}
                  aria-label="Category image"
                />
              </div>
            </div>
            {errors.image ? (
              <p className="mt-1.5 text-xs font-medium text-red-700">{errors.image}</p>
            ) : (
              <p className="mt-1.5 text-xs text-ink/55">JPG, PNG or WebP, up to 2 MB. Without an image the icon is shown.</p>
            )}
          </div>

          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="Recyclable" id="cat-recyclable" error={errors.recyclable}>
              <select id="cat-recyclable" value={form.recyclable} onChange={set('recyclable')} className={inputClass(errors.recyclable)}>
                {RECYCLABLE.map(([v, l]) => (
                  <option key={v} value={v}>
                    {l}
                  </option>
                ))}
              </select>
            </Field>
            <Field label="Biodegradable" id="cat-biodegradable" error={errors.biodegradable}>
              <select id="cat-biodegradable" value={form.biodegradable} onChange={set('biodegradable')} className={inputClass(errors.biodegradable)}>
                {BIODEGRADABLE.map(([v, l]) => (
                  <option key={v} value={v}>
                    {l}
                  </option>
                ))}
              </select>
            </Field>
            <Field label="Measured in" id="cat-unit" error={errors.unit}>
              <select id="cat-unit" value={form.unit} onChange={set('unit')} className={inputClass(errors.unit)}>
                {UNITS.map(([v, l]) => (
                  <option key={v} value={v}>
                    {l}
                  </option>
                ))}
              </select>
            </Field>
            <Field label="Reward points per unit" id="cat-points" error={errors.points_per_unit}>
              <input
                id="cat-points"
                type="number"
                min="0"
                step="0.5"
                value={form.points_per_unit}
                onChange={set('points_per_unit')}
                className={inputClass(errors.points_per_unit)}
              />
            </Field>
            <Field label="Sort order" id="cat-sort" error={errors.sort_order} hint="Lower numbers come first.">
              <input id="cat-sort" type="number" min="0" value={form.sort_order} onChange={set('sort_order')} className={inputClass(errors.sort_order)} />
            </Field>
            <Field label="Status" id="cat-status" error={errors.status}>
              <select id="cat-status" value={form.status} onChange={set('status')} className={inputClass(errors.status)}>
                <option value="active">Active (shown to everyone)</option>
                <option value="inactive">Inactive (hidden)</option>
              </select>
            </Field>
          </div>

          <Field label="Recycling information" id="cat-recycling" error={errors.recycling_info} hint="What happens to this waste after collection.">
            <textarea
              id="cat-recycling"
              value={form.recycling_info}
              onChange={set('recycling_info')}
              maxLength={2000}
              className={textarea(errors.recycling_info)}
            />
          </Field>
          <Field label="Disposal guidance" id="cat-guidance" error={errors.disposal_guidance} hint="One step per line; residents see them as a numbered list.">
            <textarea
              id="cat-guidance"
              value={form.disposal_guidance}
              onChange={set('disposal_guidance')}
              maxLength={2000}
              className={`${textarea(errors.disposal_guidance)} min-h-[120px]`}
            />
          </Field>
          <Field
            label="Safety notice"
            id="cat-safety"
            error={errors.safety_notice}
            hint="Optional. Shown in a highlighted box, e.g. for hazardous or electronic waste."
          >
            <textarea id="cat-safety" value={form.safety_notice} onChange={set('safety_notice')} maxLength={1000} className={textarea(errors.safety_notice)} />
          </Field>
        </div>

        <footer className="flex justify-end gap-3 border-t border-ink/10 px-6 py-4">
          <button type="button" onClick={onClose} disabled={busy} className="btn-outline px-5 py-2.5 text-sm">
            Cancel
          </button>
          <button type="submit" disabled={busy} className="btn-primary px-6 py-2.5 text-sm disabled:pointer-events-none disabled:opacity-70">
            {busy && <span className="h-4 w-4 animate-spin rounded-full border-2 border-white/40 border-t-white" aria-hidden="true" />}
            {busy ? 'Saving…' : category ? 'Save changes' : 'Create category'}
          </button>
        </footer>
      </form>
    </dialog>
  )
}
