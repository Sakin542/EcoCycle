import { useEffect, useRef, useState } from 'react'

const prefersReducedMotion = () =>
  typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches

// True once the element has scrolled into view (and stays true).
function useInView(threshold = 0.2) {
  const ref = useRef(null)
  const [inView, setInView] = useState(false)

  useEffect(() => {
    const el = ref.current
    if (!el || !('IntersectionObserver' in window)) {
      setInView(true)
      return
    }
    const io = new IntersectionObserver(
      ([entry]) => {
        if (entry.isIntersecting) {
          setInView(true)
          io.disconnect()
        }
      },
      { threshold },
    )
    io.observe(el)
    return () => io.disconnect()
  }, [threshold])

  return [ref, inView]
}

// A marker-pen highlight that sweeps across a key phrase when it scrolls into view.
// <p>… connects <Highlight>citizens and collectors</Highlight> …</p>
// `afterIntro` waits for the intro splash; use it only for text visible on first load.
export function Highlight({ children, delay = 0.4, bold = true, afterIntro = false }) {
  const [ref, inView] = useInView(0.6)
  return (
    <span
      ref={ref}
      className={`marker ${inView ? 'is-in' : ''} ${bold ? 'font-semibold text-ink' : ''}`}
      style={{ transitionDelay: afterIntro ? `calc(var(--intro, 0s) + ${delay}s)` : `${delay}s` }}
    >
      {children}
    </span>
  )
}

// Words slide up into place one after another the first time the text scrolls into view.
// Use it inside any heading: <h2><SplitWords text="Smart tools for a circular future" /></h2>
export function SplitWords({ text, delay = 0, stagger = 0.07 }) {
  const [ref, inView] = useInView()
  const words = text.split(' ')
  return (
    <span ref={ref} className={`split-words ${inView ? 'is-in' : ''}`}>
      {words.map((word, i) => (
        <span key={i}>
          <span className="sw-word">
            <span className="sw-inner" style={{ transitionDelay: `${delay + i * stagger}s` }}>
              {word}
            </span>
          </span>
          {i < words.length - 1 && ' '}
        </span>
      ))}
    </span>
  )
}

// Types a word, pauses, erases it and moves to the next, with a blinking caret.
// Screen readers get the whole list once instead of the letter-by-letter changes.
export function Typewriter({ words, startDelay = 0, className = '' }) {
  const [text, setText] = useState(prefersReducedMotion() ? words[0] : '')

  useEffect(() => {
    if (prefersReducedMotion()) return
    let wordIndex = 0
    let chars = 0
    let deleting = false
    let timer

    const tick = () => {
      const word = words[wordIndex]
      chars += deleting ? -1 : 1
      setText(word.slice(0, chars))

      let wait = deleting ? 45 : 95
      if (!deleting && chars === word.length) {
        deleting = true
        wait = 1800 // hold the finished word
      } else if (deleting && chars === 0) {
        deleting = false
        wordIndex = (wordIndex + 1) % words.length
        wait = 350
      }
      timer = setTimeout(tick, wait)
    }

    // wait for the intro splash too (it sets --intro on <html> while it plays)
    const intro = parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--intro')) || 0
    timer = setTimeout(tick, startDelay + intro * 1000)
    return () => clearTimeout(timer)
  }, [words, startDelay])

  return (
    <span className={className}>
      <span className="sr-only">{words.join(', ')}</span>
      <span aria-hidden="true">
        {text}
        <span className="tw-caret" />
      </span>
    </span>
  )
}

// A slim ribbon of words that scrolls sideways forever; hovering pauses it.
export function Marquee({ items }) {
  const row = (hidden) => (
    <div className="marquee-row" aria-hidden={hidden || undefined}>
      {items.map((item) => (
        <span key={item} className="flex items-center gap-4 pr-4">
          <span>{item}</span>
          <svg viewBox="0 0 24 24" className="h-3 w-3 shrink-0 text-sage-400" aria-hidden="true">
            <path d="M12 2l2.4 7.6L22 12l-7.6 2.4L12 22l-2.4-7.6L2 12l7.6-2.4z" fill="currentColor" />
          </svg>
        </span>
      ))}
    </div>
  )

  return (
    <div className="py-4">
      <div className="marquee relative overflow-hidden border-y-2 border-ink bg-forest py-2.5 font-serif text-base text-cream sm:text-lg">
        <div className="marquee-track flex w-max">
          {row(false)}
          {row(true)}
        </div>
      </div>
    </div>
  )
}
