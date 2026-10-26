import { useEffect, useRef, useState } from 'react'
import { useLocation } from 'react-router-dom'
import { LogoMark } from './icons'

const SEEN_KEY = 'ecocycle-splash-seen'

function shouldShow() {
  if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return false
  try {
    return !sessionStorage.getItem(SEEN_KEY)
  } catch {
    return true
  }
}

// Brief animated-logo intro, shown once per browser session.
export default function Splash() {
  const [phase, setPhase] = useState(() => {
    const show = shouldShow()
    // page animations read --intro so they start as the splash fades instead of underneath it
    if (show) document.documentElement.style.setProperty('--intro', '1.6s')
    return show ? 'in' : 'done'
  })

  // clear the offset on the first navigation so later pages animate immediately
  const { pathname } = useLocation()
  const firstPath = useRef(pathname)
  useEffect(() => {
    if (pathname !== firstPath.current) document.documentElement.style.setProperty('--intro', '0s')
  }, [pathname])

  useEffect(() => {
    if (phase === 'done') return
    try {
      sessionStorage.setItem(SEEN_KEY, '1')
    } catch {
      /* storage blocked: splash simply shows again next visit */
    }
    const out = setTimeout(() => setPhase('out'), 1700)
    const done = setTimeout(() => setPhase('done'), 2250)
    return () => {
      clearTimeout(out)
      clearTimeout(done)
    }
  }, []) // runs once: schedules the fade-out of the initial phase

  if (phase === 'done') return null

  return (
    <div
      className={`fixed inset-0 z-[100] grid place-items-center bg-cream transition-opacity duration-500 ${phase === 'out' ? 'opacity-0' : 'opacity-100'}`}
      onClick={() => setPhase('done')}
      aria-hidden="true"
    >
      <div className="flex flex-col items-center">
        <div className="relative h-32 w-32">
          <svg viewBox="0 0 120 120" className="absolute inset-0 h-full w-full">
            <circle cx="60" cy="60" r="48" fill="none" stroke="#D7E0C6" strokeWidth="3" />
            <circle className="splash-ring" cx="60" cy="60" r="48" fill="none" stroke="#22A045" strokeWidth="3" strokeLinecap="round" />
          </svg>
          <div className="absolute inset-0 grid place-items-center">
            <LogoMark className="h-16 w-16" />
          </div>
        </div>
        <p className="mt-5 font-serif text-4xl text-forest">
          {'EcoCycle'.split('').map((ch, i) => (
            <span key={i} className="logo-letter" style={{ animationDelay: `${0.5 + i * 0.06}s` }}>
              {ch}
            </span>
          ))}
        </p>
        <p className="rise eyebrow mt-2 !text-forest/60" style={{ animationDelay: '1.1s' }}>
          Reduce · Reuse · Recycle
        </p>
      </div>
    </div>
  )
}
