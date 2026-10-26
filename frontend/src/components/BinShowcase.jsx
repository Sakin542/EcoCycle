import binImg from '../assets/overflowing-bin.webp'
import { RecyclePaths } from './icons'

// Waste-type tags that float up out of the bin, as if being sorted. [label, dot colour, left %, delay s]
const tags = [
  ['Plastic', 'bg-sky-500', 30, 0],
  ['Paper', 'bg-amber-500', 52, 1.4],
  ['Organic', 'bg-lime-500', 40, 2.8],
  ['Metal', 'bg-slate-500', 60, 4.2],
  ['Glass', 'bg-teal-500', 34, 5.6],
]

// [top %, left %, duration s, delay s]
const flies = [
  [14, 30, 3.2, 0],
  [10, 58, 2.6, 0.8],
]

const delay = (s) => ({ animationDelay: `calc(var(--intro, 0s) + ${s}s)` })

export default function BinShowcase({ className = '' }) {
  return (
    <div className={`relative mx-auto aspect-square w-full max-w-[540px] ${className}`}>
      {/* soft backdrop + rotating recycle ring */}
      <div className="bin-breathe absolute inset-[6%] rounded-full bg-sage-200/70" aria-hidden="true" />
      <div className="absolute inset-[2%] animate-spin-slow rounded-full border-2 border-dashed border-forest/20" aria-hidden="true" />
      {[0, 120, 240].map((deg) => (
        <div key={deg} className="orbit absolute inset-[2%]" style={{ '--start': `${deg}deg` }} aria-hidden="true">
          <span className="orbit-badge absolute left-1/2 top-0 -ml-5 -mt-5 grid h-10 w-10 place-items-center rounded-full bg-forest shadow-lg ring-4 ring-cream">
            <svg viewBox="0 0 24 24" className="h-5 w-5">
              <RecyclePaths />
            </svg>
          </span>
        </div>
      ))}

      {/* ground shadow */}
      <div className="bin-shadow absolute bottom-[9%] left-1/2 h-6 w-[62%] -translate-x-1/2 rounded-[50%] bg-ink/15 blur-md" aria-hidden="true" />

      {/* the bin */}
      <div className="bin-drop absolute inset-[10%]" style={delay(0.2)}>
        <img
          src={binImg}
          alt="An overflowing green wheelie bin surrounded by litter"
          width="760"
          height="751"
          className="bin-wobble h-full w-full object-contain drop-shadow-[0_12px_18px_rgba(28,42,32,0.18)]"
        />
      </div>

      {/* buzzing flies */}
      {flies.map(([top, left, dur, d], i) => (
        <svg
          key={i}
          viewBox="0 0 20 14"
          className="fly absolute h-4 w-5"
          style={{ top: `${top}%`, left: `${left}%`, animationDuration: `${dur}s`, animationDelay: `${d}s` }}
          aria-hidden="true"
        >
          <ellipse cx="6" cy="4" rx="5" ry="3" fill="#CFE3F0" opacity=".85" className="wing" />
          <ellipse cx="14" cy="4" rx="5" ry="3" fill="#CFE3F0" opacity=".85" className="wing" />
          <ellipse cx="10" cy="9" rx="3.2" ry="4" fill="#1C2A20" />
        </svg>
      ))}

      {/* sorted tags rising out of the bin */}
      {tags.map(([label, dot, left, d]) => (
        <span
          key={label}
          className="tag-rise absolute top-[22%] flex items-center gap-1.5 rounded-full bg-cream px-3 py-1 text-xs font-semibold text-forest shadow-card ring-1 ring-forest/10"
          style={{ left: `${left}%`, ...delay(1.2 + d) }}
          aria-hidden="true"
        >
          <span className={`h-2 w-2 rounded-full ${dot}`} />
          {label}
        </span>
      ))}
    </div>
  )
}
