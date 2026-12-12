// Site-wide animated backdrop: hand-drawn ink doodles that float gently behind every page.
// It sits fixed behind all content (-z-10), ignores the pointer, and stands still when
// the visitor has reduced motion turned on (see the prefers-reduced-motion rule in index.css).

// pathLength=1 lets the redraw animation work in whole-outline units whatever the shape's size
const ink = { stroke: '#1C2A20', strokeWidth: 1.8, strokeLinejoin: 'round', strokeLinecap: 'round', pathLength: 1 }

// Each doodle is drawn in the same style as the icon set: ink outline + flat sage fill.
const doodles = {
  leaf: (
    <svg viewBox="0 0 48 48">
      <path {...ink} d="M8 42C4 20 18 6 42 4c2 24-12 38-34 38z" fill="#8FB07A" />
      <path {...ink} d="M8 42L30 18M18 31l-1-9M18 31h9M25 24l-1-7M25 24h8" fill="none" />
    </svg>
  ),
  leafDark: (
    <svg viewBox="0 0 48 48">
      <path {...ink} d="M8 42C4 20 18 6 42 4c2 24-12 38-34 38z" fill="#5C8A4E" />
      <path {...ink} d="M8 42L30 18" fill="none" />
    </svg>
  ),
  sprig: (
    <svg viewBox="0 0 64 80">
      <path {...ink} d="M30 78C28 58 30 38 40 14" fill="none" />
      <path {...ink} d="M40 14c-2-8 3-12 8-12-1 7-3 11-8 12z" fill="#5C8A4E" />
      <path {...ink} d="M36 32c4-9 13-11 18-10-3 8-9 12-18 10z" fill="#8FB07A" />
      <path {...ink} d="M32 48c-6-7-15-7-20-5 4 7 11 9 20 5z" fill="#5C8A4E" />
      <path {...ink} d="M31 62c4-8 12-10 17-9-3 7-9 11-17 9z" fill="#8FB07A" />
    </svg>
  ),
  recycle: (
    <svg viewBox="0 0 24 24">
      <g fill="none" stroke="#2E7D3E" strokeWidth="1.9" strokeLinecap="round" strokeLinejoin="round">
        <path d="M7 19H4.8a1.8 1.8 0 01-1.6-2.7L5.2 13" />
        <path d="M11 19h8.2a1.8 1.8 0 001.6-2.7l-1.2-2" />
        <path d="M14 16l-3 3 3 3" />
        <path d="M8.3 7.8L10.4 4.3a1.8 1.8 0 013.1 0l1.3 2.2" />
        <path d="M13.7 4.1L18 6.3l-1.2 4" />
        <path d="M8.6 13.1l-3.4-1.5-1.6 4" />
      </g>
    </svg>
  ),
  bottle: (
    <svg viewBox="0 0 48 48">
      <path {...ink} d="M20 4h8v6l4 6v26a3 3 0 01-3 3H19a3 3 0 01-3-3V16l4-6z" fill="#CFE6EE" />
      <path {...ink} d="M16 24h16M16 34h16" fill="none" />
    </svg>
  ),
  bin: (
    <svg viewBox="0 0 48 48">
      <path {...ink} d="M12 14h24l-3 28H15z" fill="#22A045" />
      <path {...ink} d="M9 14h30M20 9h8M20 20v16M28 20v16" fill="none" />
    </svg>
  ),
  sun: (
    <svg viewBox="0 0 48 48">
      <circle {...ink} cx="24" cy="24" r="8" fill="#F2D27A" />
      <path {...ink} d="M24 5v6M24 37v6M5 24h6M37 24h6M11 11l4 4M33 33l4 4M37 11l-4 4M15 33l-4 4" fill="none" />
    </svg>
  ),
  heart: (
    <svg viewBox="0 0 48 48">
      <path {...ink} d="M24 40C10 30 6 22 10 15c4-6 11-5 14 1 3-6 10-7 14-1 4 7 0 15-14 25z" fill="#C7DDB8" />
    </svg>
  ),
  drop: (
    <svg viewBox="0 0 48 48">
      <path {...ink} d="M24 5c8 12 12 18 12 25a12 12 0 01-24 0c0-7 4-13 12-25z" fill="#BFE0E8" />
      <path {...ink} d="M18 30a6 6 0 004 6" fill="none" />
    </svg>
  ),
  can: (
    <svg viewBox="0 0 48 48">
      <rect {...ink} x="14" y="8" width="20" height="32" rx="4" fill="#E6C77A" />
      <path {...ink} d="M14 15h20M14 33h20" fill="none" />
    </svg>
  ),
}

// [doodle, left %, top %, size px, bob duration s, delay s, tilt from deg, tilt to deg, redraws?, hide on phones?]
const layout = [
  ['leaf', 4, 12, 44, 4.2, -1, -10, 4, false, false],
  ['sprig', 90, 8, 64, 5.1, -3, -6, 8, true, false],
  ['recycle', 47, 30, 40, 3.6, -2, -12, 2, false, true],
  ['bottle', 82, 30, 42, 4.8, -4, 0, 10, false, false],
  ['sun', 50, 5, 44, 5.6, -1.5, -8, 8, false, true],
  ['heart', 94, 56, 38, 3.9, -2.5, -10, 6, true, false],
  ['leafDark', 6, 78, 40, 4.5, -0.5, -4, 12, false, false],
  ['bin', 30, 88, 42, 5.3, -3.5, -6, 6, false, true],
  ['drop', 70, 82, 36, 4.1, -2, -8, 4, false, false],
  ['can', 88, 90, 38, 4.7, -1, -2, 12, false, true],
  ['sprig', 40, 52, 58, 5.8, -4.5, -8, 6, false, true],
  ['leaf', 62, 40, 40, 3.7, -0.8, -12, 2, true, true],
  ['recycle', 24, 26, 36, 4.4, -3.2, -6, 10, false, true],
  ['heart', 56, 70, 34, 5.0, -2.2, -10, 4, false, true],
  ['leafDark', 74, 12, 38, 4.3, -1.7, -4, 10, false, false],
  ['drop', 2, 60, 34, 3.8, -2.8, -8, 8, false, true],
]

export default function SketchBackground() {
  return (
    <div className="pointer-events-none fixed inset-0 -z-10 overflow-hidden" aria-hidden="true">
      {layout.map(([name, left, top, size, dur, delay, from, to, redraws, desktopOnly], i) => (
        <div
          key={i}
          className={`doodle-float absolute opacity-40 ${redraws ? 'doodle-redraw' : ''} ${desktopOnly ? 'hidden md:block' : ''}`}
          style={{
            left: `${left}%`,
            top: `${top}%`,
            width: size,
            height: size,
            animationDuration: `${dur}s`,
            animationDelay: `${delay}s`,
            '--tilt-from': `${from}deg`,
            '--tilt-to': `${to}deg`,
          }}
        >
          {doodles[name]}
        </div>
      ))}
    </div>
  )
}
