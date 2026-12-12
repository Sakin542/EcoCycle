// Hand-drawn style icon set used across the landing page.
const INK = '#1C2A20'

const stroke = { stroke: INK, strokeWidth: 1.8, strokeLinejoin: 'round', strokeLinecap: 'round' }

// Leaf triad: three leaves in a recycling triangle grow in on load, then turn a third at a time.
// `light` swaps the dark leaf for cream so it stays visible on dark backgrounds.
export function LogoMark({ className = 'h-9 w-9', light = false }) {
  return (
    <svg viewBox="0 0 48 48" className={`logo-mark ${className}`} aria-hidden="true">
      <g className="logo-triad">
        {[
          [light ? '#F4F2EA' : '#1F4A2E', 0],
          ['#22A045', 120],
          ['#8FB07A', 240],
        ].map(([fill, angle], i) => (
          <g key={angle} transform={`rotate(${angle} 24 25)`}>
            <path className="logo-leaf" style={{ animationDelay: `${i * 0.12}s` }} d="M24 23C17 18 17 9 24 3c7 6 7 15 0 20z" fill={fill} />
          </g>
        ))}
        <circle cx="24" cy="25" r="2.4" fill={light ? '#1F4A2E' : '#F4F2EA'} />
      </g>
    </svg>
  )
}

// Word mark whose letters rise in one after another; `light` is for dark backgrounds.
export function Logo({ light = false, size = 'text-[28px]', delay = 0.25 }) {
  return (
    <span className="flex items-center gap-2">
      <LogoMark light={light} />
      <span className={`font-serif leading-none ${size} ${light ? 'text-white' : 'text-forest'}`} aria-label="EcoCycle">
        {'EcoCycle'.split('').map((ch, i) => (
          <span key={i} aria-hidden="true" className={`logo-letter ${i >= 3 && !light ? 'text-[#2E7D3E]' : ''}`} style={{ animationDelay: `calc(var(--intro, 0s) + ${delay + i * 0.05}s)` }}>
            {ch}
          </span>
        ))}
      </span>
    </span>
  )
}

export function Sprig({ className = '', color = '#5C8A4E' }) {
  return (
    <svg viewBox="0 0 64 80" className={className} aria-hidden="true">
      <path d="M30 78C28 58 30 38 40 14" stroke={color} strokeWidth="2" fill="none" strokeLinecap="round" />
      <path d="M40 14c-2-8 3-12 8-12-1 7-3 11-8 12z" fill={color} />
      <path d="M36 32c4-9 13-11 18-10-3 8-9 12-18 10z" fill={color} />
      <path d="M32 48c-6-7-15-7-20-5 4 7 11 9 20 5z" fill={color} />
      <path d="M31 62c4-8 12-10 17-9-3 7-9 11-17 9z" fill={color} />
    </svg>
  )
}

export function Bins({ className = 'h-12' }) {
  // bin-hop / bin-lid only move inside the How It Works section (see .hiw rules in index.css)
  const bin = (x, c) => (
    <g transform={`translate(${x} 0)`} {...stroke}>
      <g className="bin-hop">
        <g className="bin-lid">
          <rect x="11" y="2" width="10" height="5" rx="1.5" fill={c} />
          <rect x="1" y="6" width="30" height="6" rx="2" fill={c} />
        </g>
        <path d="M4 12h24l-3 30H7z" fill={c} />
        <path d="M12 18v18M16 18v18M20 18v18" opacity=".55" fill="none" />
      </g>
    </g>
  )
  return (
    <svg viewBox="-2 -1 104 46" className={className} style={{ overflow: 'visible' }} aria-hidden="true">
      {bin(0, '#E5484D')}
      {bin(34, '#F2C230')}
      {bin(68, '#22A045')}
    </svg>
  )
}

export function MapPin({ className = 'h-12' }) {
  return (
    <svg viewBox="0 0 56 52" className={className} aria-hidden="true">
      <g {...stroke}>
        <path d="M3 22l15-5 14 5 20-5v29l-20 5-14-5-15 5z" fill="#6FBF5A" />
        <path d="M18 17v29M32 22v29" fill="none" />
        <path d="M8 34c6-4 10 2 16-2s10 4 16 0 8-2 10-3" fill="none" opacity=".5" />
        <path d="M32 2c-7 0-11 5-11 11 0 7 11 18 11 18s11-11 11-18c0-6-4-11-11-11z" fill="#E5484D" />
        <circle cx="32" cy="13" r="4" fill="#F4F2EA" />
      </g>
    </svg>
  )
}

export function LeafBadge({ className = 'h-12' }) {
  return (
    <svg viewBox="0 0 48 48" className={className} aria-hidden="true">
      <g {...stroke}>
        <path d="M6 42C4 21 18 5 44 4c1 24-13 39-38 38z" fill="#2E9E47" />
        <path d="M8 40L34 14M18 30h9M24 24v-8M14 34v-6" fill="none" stroke="#E8F5E0" />
      </g>
    </svg>
  )
}

export function Trophy({ className = 'h-12' }) {
  return (
    <svg viewBox="0 0 52 52" className={className} aria-hidden="true">
      <g {...stroke}>
        <path d="M14 6h24v12c0 8-5 14-12 14S14 26 14 18z" fill="#E9B730" />
        <path d="M14 10H6c0 8 4 12 9 13M38 10h8c0 8-4 12-9 13" fill="none" />
        <path d="M22 32h8l1 7H21z" fill="#E9B730" />
        <rect x="15" y="39" width="22" height="7" rx="1.5" fill="#B9861A" />
        <path d="M26 11l2 4.3 4.6.6-3.4 3.2.9 4.6L26 21.4l-4.1 2.3.9-4.6-3.4-3.2 4.6-.6z" fill="#FFF3C4" />
      </g>
    </svg>
  )
}

export function Community({ className = 'h-12' }) {
  return (
    <svg viewBox="0 0 56 48" className={className} aria-hidden="true">
      <g {...stroke}>
        <circle cx="12" cy="16" r="6" fill="#4E9A5B" />
        <path d="M2 40c0-9 4-15 10-15s10 6 10 15z" fill="#4E9A5B" />
        <circle cx="44" cy="16" r="6" fill="#4E9A5B" />
        <path d="M34 40c0-9 4-15 10-15s10 6 10 15z" fill="#4E9A5B" />
        <circle cx="28" cy="11" r="7.5" fill="#2E7D3E" />
        <path d="M15 44c0-12 6-19 13-19s13 7 13 19z" fill="#2E7D3E" />
      </g>
    </svg>
  )
}

export function CalendarCheck({ className = 'h-14' }) {
  return (
    <svg viewBox="0 0 64 60" className={className} style={{ overflow: 'visible' }} aria-hidden="true">
      <g {...stroke}>
        <rect x="3" y="8" width="48" height="44" rx="4" fill="#F7F3E3" />
        <path d="M3 18h48" fill="none" />
        <path d="M3 12a4 4 0 014-4h40a4 4 0 014 4v6H3z" fill="#4E9A5B" />
        <path d="M13 3v9M22 3v9M32 3v9M41 3v9" fill="none" />
        {[0, 1, 2, 3].map((r) =>
          [0, 1, 2, 3].map((c) => (
            <rect
              key={`${r}${c}`}
              className={`cal-day cal-day-${r * 4 + c}`}
              x={9 + c * 10}
              y={23 + r * 7}
              width="6"
              height="3.5"
              rx="1"
              fill="#1C2A20"
              stroke="none"
              opacity=".75"
            />
          )),
        )}
        <g className="cal-check">
          <circle cx="50" cy="46" r="11" fill="#22A045" />
          <path className="cal-tick" pathLength="1" d="M44.5 46.5l4 4 7-8" fill="none" stroke="#fff" strokeWidth="2.6" />
        </g>
      </g>
    </svg>
  )
}

// Three chasing arrows on a 24x24 grid, as a bare <g> so it can be placed inside other SVGs.
export function RecyclePaths({ color = '#fff' }) {
  return (
    <g fill="none" stroke={color} strokeWidth="1.9" strokeLinecap="round" strokeLinejoin="round">
      <path d="M7 19H4.8a1.8 1.8 0 01-1.6-2.7L5.2 13" />
      <path d="M11 19h8.2a1.8 1.8 0 001.6-2.7l-1.2-2" />
      <path d="M14 16l-3 3 3 3" />
      <path d="M8.3 7.8L10.4 4.3a1.8 1.8 0 013.1 0l1.3 2.2" />
      <path d="M13.7 4.1L18 6.3l-1.2 4" />
      <path d="M8.6 13.1l-3.4-1.5-1.6 4" />
    </g>
  )
}

export function Truck({ className = 'h-16' }) {
  return (
    <svg viewBox="0 0 108 64" className={className} style={{ overflow: 'visible' }} aria-hidden="true">
      {/* exhaust puffs (only shown in How It Works) */}
      <g fill="#CFD8C4" stroke="#1C2A20" strokeWidth="1.2">
        <circle className="truck-puff" cx="-2" cy="44" r="3.5" />
        <circle className="truck-puff truck-puff-2" cx="-2" cy="44" r="3" />
      </g>
      <g {...stroke}>
        <rect x="3" y="6" width="66" height="42" rx="3" fill="#2E9E47" />
        <path d="M69 20h18l14 16v12H69z" fill="#2E9E47" />
        <path d="M75 25h11l8 10H75z" fill="#CFEFD6" />
        <path d="M3 48h98" fill="none" />
        {[22, 84].map((cx) => (
          <g key={cx} className="truck-wheel">
            <circle cx={cx} cy="51" r="8" fill="#2B2B2B" />
            <circle cx={cx} cy="51" r="3" fill="#D9D9D9" />
            <path d={`M${cx - 6} 51h12M${cx} 45v12`} stroke="#D9D9D9" strokeWidth="1.4" fill="none" opacity=".6" />
          </g>
        ))}
      </g>
      <g transform="translate(9 10) scale(1.15)">
        <g className="truck-recycle">
          <RecyclePaths />
        </g>
      </g>
      <g transform="translate(36 10) scale(1.15)">
        <g className="truck-recycle">
          <RecyclePaths />
        </g>
      </g>
    </svg>
  )
}

/* line icons used in the tips strip */
const line = { fill: 'none', stroke: '#2E6B3E', strokeWidth: 1.8, strokeLinecap: 'round', strokeLinejoin: 'round' }

export function Jar({ className = 'h-10' }) {
  return (
    <svg viewBox="0 0 40 48" className={className} aria-hidden="true">
      <g {...line}>
        <rect x="10" y="4" width="20" height="7" rx="2" fill="#D7E0C6" />
        <path d="M11 11c-4 3-6 6-6 11v18a4 4 0 004 4h22a4 4 0 004-4V22c0-5-2-8-6-11z" fill="#E8ECDD" />
        <path d="M5 22h30M5 36h30" />
      </g>
    </svg>
  )
}

export function Bag({ className = 'h-10' }) {
  return (
    <svg viewBox="0 0 40 48" className={className} aria-hidden="true">
      <g {...line}>
        <path d="M5 16h30l-2 28H7z" fill="#B9D59A" />
        <path d="M13 20v-8a7 7 0 0114 0v8" />
        <path d="M20 39c-5-3-6-8-1-13 5 2 6 8 1 13zM20 39v-9" />
      </g>
    </svg>
  )
}

export function Compost({ className = 'h-10' }) {
  return (
    <svg viewBox="0 0 48 48" className={className} aria-hidden="true">
      <g {...line}>
        <circle cx="24" cy="24" r="20" fill="#E8ECDD" />
        <path d="M24 38V22" />
        <path d="M24 26c-8 0-12-5-12-12 8 0 12 5 12 12zM24 22c0-7 4-11 12-11 0 7-4 11-12 11z" fill="#8FB07A" />
        <path d="M14 38h20" />
      </g>
    </svg>
  )
}

export function Recycle({ className = 'h-10' }) {
  return (
    <svg viewBox="0 0 24 24" className={className} aria-hidden="true">
      <RecyclePaths color="#2E6B3E" />
    </svg>
  )
}

/* UI glyphs */
export function ArrowRight({ className = 'h-4 w-4' }) {
  return (
    <svg viewBox="0 0 24 24" className={className} fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
      <path d="M4 12h16M14 6l6 6-6 6" />
    </svg>
  )
}

export function MenuIcon({ open, className = 'h-6 w-6' }) {
  return (
    <svg viewBox="0 0 24 24" className={className} fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" aria-hidden="true">
      {open ? <path d="M6 6l12 12M18 6L6 18" /> : <path d="M4 7h16M4 12h16M4 17h16" />}
    </svg>
  )
}
