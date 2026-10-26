// Hand-drawn style SVG illustrations: a "Go Green" activist and a decorative leaf.
const INK = '#1C2A20'
const line = { stroke: INK, strokeWidth: 2.4, strokeLinejoin: 'round', strokeLinecap: 'round' }

export function GoGreenIllustration({ className = '' }) {
  return (
    <svg viewBox="0 0 220 290" className={className} role="img" aria-label="A volunteer holding a Go Green sign">
      {/* stick */}
      <path d="M58 70l60 205" stroke="#6B4A2B" strokeWidth="6" strokeLinecap="round" />
      {/* sign */}
      <g transform="rotate(-14 70 50)">
      <g className="origin-[60px_95px] animate-sway">
        <rect x="8" y="10" width="124" height="84" rx="3" fill="#F7F1DE" {...line} />
        <text x="22" y="52" fontFamily="Caveat, cursive" fontWeight="700" fontSize="32" fill={INK}>
          Go
        </text>
        <text x="40" y="82" fontFamily="Caveat, cursive" fontWeight="700" fontSize="32" fill={INK}>
          Green!
        </text>
        <path d="M84 40c-2-12 8-20 22-20-2 12-10 20-22 20z" fill="#22A845" {...line} strokeWidth="1.8" />
        <path d="M100 46c6-10 18-12 26-8-6 10-16 12-26 8z" fill="#2EB04F" {...line} strokeWidth="1.8" />
      </g>
      </g>
      <g {...line}>
        {/* body */}
        <path d="M100 168c-14 20-18 60-16 100h96c4-40-2-80-18-100z" fill="#8FB07A" />
        <path d="M128 172l8 96M100 230h14M160 230h12" fill="none" />
        {/* hijab */}
        <path d="M108 120c-4-34 54-40 58-4 2 20-4 42-12 56-12 6-28 6-40 0-6-14-8-32-6-52z" fill="#1FA043" />
        {/* face */}
        <path d="M118 124c0-16 34-18 36 0 0 18-6 30-18 30s-18-12-18-30z" fill="#C98552" />
        <circle cx="128" cy="128" r="6" fill="none" strokeWidth="1.8" />
        <circle cx="145" cy="128" r="6" fill="none" strokeWidth="1.8" />
        <path d="M134 128h5M131 142q6 4 11 0" fill="none" strokeWidth="1.8" />
        {/* arms holding the stick */}
        <path d="M110 182c-14 10-26 24-30 40l14 6c6-14 16-24 26-30z" fill="#8FB07A" />
        <path d="M166 186c-10 18-30 34-56 42l2 12c32-6 54-22 66-46z" fill="#8FB07A" />
        <ellipse cx="88" cy="226" rx="9" ry="8" fill="#C98552" />
        <ellipse cx="108" cy="238" rx="9" ry="8" fill="#C98552" />
        {/* feet */}
        <path d="M96 268h30v12H90c-2-6 0-12 6-12zM146 268h30c6 0 8 6 6 12h-36z" fill="#F7F1DE" />
      </g>
      {/* little sprouts */}
      <g fill="#5C8A4E" stroke={INK} strokeWidth="1.6">
        <path d="M32 282c-2-10 2-18 10-22 2 10-2 18-10 22zM30 282c-6-6-14-8-20-6 4 6 12 8 20 6z" />
        <path d="M200 282c-2-12 4-20 12-24 2 12-4 20-12 24z" />
      </g>
    </svg>
  )
}

// Large decorative leaf used in the tips strip.
export function BigLeaf({ className = '' }) {
  return (
    <svg viewBox="0 0 120 120" className={className} aria-hidden="true">
      <path d="M14 112C10 60 44 18 108 10c4 60-32 98-94 102z" fill="#5C8A4E" stroke={INK} strokeWidth="2" strokeLinejoin="round" />
      <path d="M18 108L88 32M42 82l-2-22M42 82h22M62 60l-2-18M62 60h20" fill="none" stroke="#DCE8CF" strokeWidth="2" strokeLinecap="round" />
    </svg>
  )
}
