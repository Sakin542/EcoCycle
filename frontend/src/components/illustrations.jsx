// Hand-drawn style SVG illustrations.
const INK = '#1C2A20'

// Large decorative leaf used in the tips strip.
export function BigLeaf({ className = '' }) {
  return (
    <svg viewBox="0 0 120 120" className={className} aria-hidden="true">
      <path d="M14 112C10 60 44 18 108 10c4 60-32 98-94 102z" fill="#5C8A4E" stroke={INK} strokeWidth="2" strokeLinejoin="round" />
      <path d="M18 108L88 32M42 82l-2-22M42 82h22M62 60l-2-18M62 60h20" fill="none" stroke="#DCE8CF" strokeWidth="2" strokeLinecap="round" />
    </svg>
  )
}
