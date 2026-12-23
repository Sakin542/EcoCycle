import { useEffect, useRef, useState } from 'react'

export const MAX_IMAGES = 5
const MAX_BYTES = 5 * 1024 * 1024
const MAX_EDGE = 2048
const TYPES = ['image/jpeg', 'image/png', 'image/webp']

/**
 * Shrinks large photos in the browser before upload: phone photos are often
 * 8–12 MB and 4000+ px. Drawing to a canvas also drops EXIF data (location,
 * device). The server re-checks and re-encodes everything anyway.
 */
async function prepare(file) {
  if (!TYPES.includes(file.type)) throw new Error(`${file.name}: use a JPG, PNG or WebP photo.`)

  let bitmap
  try {
    bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' })
  } catch {
    throw new Error(`${file.name} could not be read as an image.`)
  }

  const scale = Math.min(1, MAX_EDGE / Math.max(bitmap.width, bitmap.height))
  if (bitmap.width < 100 || bitmap.height < 100) throw new Error(`${file.name} is too small; photos need to be at least 100 × 100 pixels.`)

  if (scale === 1 && file.size <= MAX_BYTES && file.type !== 'image/jpeg') {
    bitmap.close?.()
    return file
  }

  const canvas = document.createElement('canvas')
  canvas.width = Math.round(bitmap.width * scale)
  canvas.height = Math.round(bitmap.height * scale)
  canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height)
  bitmap.close?.()

  const type = file.type === 'image/png' ? 'image/png' : 'image/jpeg'
  const blob = await new Promise((resolve) => canvas.toBlob(resolve, type, 0.85))
  if (!blob || blob.size > MAX_BYTES) throw new Error(`${file.name} is still larger than 5 MB after resizing.`)
  const name = file.name.replace(/\.[^.]+$/, '') + (type === 'image/png' ? '.png' : '.jpg')
  return new File([blob], name, { type })
}

/**
 * Choose up to MAX_IMAGES photos, see previews, remove any before submitting.
 * `value`: File[]; `onChange(files)`. `existing`: photos already on the report (counted toward the limit).
 */
export default function ImagePicker({ value, onChange, existing = 0, error, required = false, id = 'report-images' }) {
  const input = useRef(null)
  const [previews, setPreviews] = useState([])
  const [busy, setBusy] = useState(false)
  const [problem, setProblem] = useState('')
  const room = MAX_IMAGES - existing - value.length

  useEffect(() => {
    const urls = value.map((f) => URL.createObjectURL(f))
    setPreviews(urls)
    return () => urls.forEach((u) => URL.revokeObjectURL(u))
  }, [value])

  const pick = async (e) => {
    const files = Array.from(e.target.files || [])
    e.target.value = ''
    if (!files.length) return
    setProblem('')
    setBusy(true)
    const accepted = []
    const errors = []
    for (const file of files.slice(0, Math.max(room, 0))) {
      try {
        accepted.push(await prepare(file))
      } catch (err) {
        errors.push(err.message)
      }
    }
    if (files.length > room) errors.push(`Only ${MAX_IMAGES} photos are allowed per report.`)
    setBusy(false)
    setProblem(errors.join(' '))
    if (accepted.length) onChange([...value, ...accepted])
  }

  const message = problem || error

  return (
    <div>
      <div className="flex flex-wrap gap-3">
        {value.map((file, i) => (
          <figure key={previews[i] ?? i} className="relative h-24 w-24 overflow-hidden rounded-xl ring-1 ring-ink/10">
            {previews[i] && <img src={previews[i]} alt={`Selected photo ${i + 1}`} className="h-full w-full object-cover" />}
            <button
              type="button"
              onClick={() => onChange(value.filter((_, j) => j !== i))}
              className="absolute right-1 top-1 grid h-7 w-7 place-items-center rounded-full bg-ink/70 text-base leading-none text-white hover:bg-red-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white"
              aria-label={`Remove photo ${i + 1}`}
            >
              ×
            </button>
          </figure>
        ))}
        {room > 0 && (
          <button
            type="button"
            onClick={() => input.current?.click()}
            disabled={busy}
            aria-describedby={`${id}-hint`}
            className={`grid h-24 w-24 place-items-center rounded-xl border-2 border-dashed text-center text-xs font-semibold transition disabled:opacity-60 ${
              message ? 'border-red-300 text-red-700' : 'border-forest/30 text-forest hover:border-forest hover:bg-sage-100/60'
            }`}
          >
            {busy ? (
              'Preparing…'
            ) : (
              <span>
                <span className="block text-2xl leading-none">+</span>
                Add photo
              </span>
            )}
          </button>
        )}
      </div>
      <input
        ref={input}
        id={id}
        type="file"
        accept="image/jpeg,image/png,image/webp"
        multiple
        onChange={pick}
        className="sr-only"
        tabIndex={-1}
        aria-label="Choose photos"
      />
      {message ? (
        <p className="mt-2 text-xs font-medium text-red-700" role="alert">
          {message}
        </p>
      ) : (
        <p id={`${id}-hint`} className="mt-2 text-xs text-ink/55">
          {required ? 'At least one photo is needed. ' : ''}JPG, PNG or WebP, up to {MAX_IMAGES} photos. Large photos are resized and their location data
          removed before upload.
        </p>
      )}
    </div>
  )
}
