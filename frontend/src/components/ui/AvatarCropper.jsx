import { useEffect, useRef, useState } from 'react'

const VIEW = 260 // px, the square the user frames (fits a 360 px phone)
const OUT = 600 // px, the saved square: sharp in every avatar size on high-density screens
const MAX_ZOOM = 4

// "Adjust photo": drag and zoom so the face fills the circle, then the chosen square is saved.
// A tall half-body photo otherwise shows the face tiny in small avatars (top bar, phones).
export default function AvatarCropper({ file, onCancel, onDone }) {
  const [src, setSrc] = useState(null)
  const [nat, setNat] = useState(null) // natural size
  const [zoom, setZoom] = useState(1)
  const [pos, setPos] = useState({ x: 0, y: 0 }) // image centre offset from the view centre, px
  const drag = useRef(null)
  const imgRef = useRef(null)
  const dialog = useRef(null)

  useEffect(() => {
    const url = URL.createObjectURL(file)
    setSrc(url)
    return () => URL.revokeObjectURL(url)
  }, [file])

  useEffect(() => {
    dialog.current?.focus()
    const esc = (e) => e.key === 'Escape' && onCancel()
    window.addEventListener('keydown', esc)
    return () => window.removeEventListener('keydown', esc)
  }, [onCancel])

  const base = nat ? VIEW / Math.min(nat.w, nat.h) : 1
  const dw = nat ? nat.w * base * zoom : VIEW
  const dh = nat ? nat.h * base * zoom : VIEW
  const clamp = (p, z = zoom) => {
    const w = nat ? nat.w * base * z : VIEW
    const h = nat ? nat.h * base * z : VIEW
    const mx = (w - VIEW) / 2
    const my = (h - VIEW) / 2
    return { x: Math.max(-mx, Math.min(mx, p.x)), y: Math.max(-my, Math.min(my, p.y)) }
  }

  const loaded = (e) => {
    const n = { w: e.currentTarget.naturalWidth, h: e.currentTarget.naturalHeight }
    setNat(n)
    // Portraits: start on the upper part, where the face usually is.
    const b = VIEW / Math.min(n.w, n.h)
    setPos({ x: 0, y: n.h > n.w ? ((n.h * b - VIEW) / 2) * 0.6 : 0 })
  }
  const setZoomTo = (z) => {
    const next = Math.max(1, Math.min(MAX_ZOOM, z))
    setZoom(next)
    setPos((p) => clamp(p, next))
  }

  const down = (e) => {
    e.currentTarget.setPointerCapture(e.pointerId)
    drag.current = { sx: e.clientX, sy: e.clientY, ...pos }
  }
  const move = (e) => {
    if (!drag.current) return
    setPos(clamp({ x: drag.current.x + e.clientX - drag.current.sx, y: drag.current.y + e.clientY - drag.current.sy }))
  }
  const up = () => (drag.current = null)
  const key = (e) => {
    const step = { ArrowLeft: [8, 0], ArrowRight: [-8, 0], ArrowUp: [0, 8], ArrowDown: [0, -8] }[e.key]
    if (step) {
      e.preventDefault()
      setPos((p) => clamp({ x: p.x + step[0], y: p.y + step[1] }))
    }
    if (e.key === '+' || e.key === '=') setZoomTo(zoom + 0.2)
    if (e.key === '-') setZoomTo(zoom - 0.2)
  }

  const save = () => {
    const scale = base * zoom // displayed px per image px
    const sx = nat.w / 2 - (VIEW / 2 + pos.x) / scale
    const sy = nat.h / 2 - (VIEW / 2 + pos.y) / scale
    const side = VIEW / scale
    const canvas = document.createElement('canvas')
    canvas.width = canvas.height = Math.min(OUT, Math.round(side)) || OUT
    const ctx = canvas.getContext('2d')
    ctx.imageSmoothingQuality = 'high'
    ctx.drawImage(imgRef.current, sx, sy, side, side, 0, 0, canvas.width, canvas.height)
    canvas.toBlob((blob) => blob && onDone(new File([blob], 'profile.jpg', { type: 'image/jpeg' })), 'image/jpeg', 0.92)
  }

  return (
    <div className="fixed inset-0 z-[90] grid place-items-center bg-ink/50 p-4" onClick={onCancel}>
      <div
        ref={dialog}
        tabIndex={-1}
        role="dialog"
        aria-modal="true"
        aria-labelledby="crop-title"
        className="w-full max-w-sm rounded-2xl bg-[#FBFAF5] p-5 shadow-card outline-none"
        onClick={(e) => e.stopPropagation()}
      >
        <h2 id="crop-title" className="font-serif text-xl text-forest">Adjust photo</h2>
        <p className="mt-1 text-xs text-ink/60">Drag to move, and zoom so your face fills the circle.</p>

        <div
          className="relative mx-auto mt-4 cursor-grab touch-none select-none overflow-hidden rounded-xl bg-ink/10 focus:outline-none focus:ring-4 focus:ring-leaf/30 active:cursor-grabbing"
          style={{ width: VIEW, height: VIEW }}
          onPointerDown={down}
          onPointerMove={move}
          onPointerUp={up}
          onPointerCancel={up}
          onWheel={(e) => setZoomTo(zoom - e.deltaY * 0.002)}
          onKeyDown={key}
          tabIndex={0}
          role="img"
          aria-label="Photo framing area. Use the arrow keys to move and plus or minus to zoom."
        >
          {src && (
            <img
              ref={imgRef}
              src={src}
              alt=""
              onLoad={loaded}
              draggable={false}
              className="pointer-events-none absolute left-1/2 top-1/2 max-w-none"
              style={{ width: dw, height: dh, transform: `translate(calc(-50% + ${pos.x}px), calc(-50% + ${pos.y}px))` }}
            />
          )}
          {/* the circle the avatar will show */}
          <div className="pointer-events-none absolute inset-0 rounded-full shadow-[0_0_0_999px_rgba(251,250,245,0.75)] ring-2 ring-white" />
        </div>

        <label className="mt-4 flex items-center gap-3 text-xs font-semibold text-ink/70">
          Zoom
          <input type="range" min="1" max={MAX_ZOOM} step="0.01" value={zoom} onChange={(e) => setZoomTo(Number(e.target.value))} className="w-full accent-forest" />
        </label>

        <div className="mt-5 flex justify-end gap-2">
          <button type="button" onClick={onCancel} className="btn-outline px-4 py-2 text-xs">
            Cancel
          </button>
          <button type="button" onClick={save} disabled={!nat} className="btn-primary px-5 py-2 text-xs">
            Use photo
          </button>
        </div>
      </div>
    </div>
  )
}
