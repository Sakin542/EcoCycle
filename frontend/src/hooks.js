import { useEffect } from 'react'

// Adds `is-visible` to every `.reveal` element once it scrolls into view. It also sets `data-revealed`, which React
// never manages, so an element stays visible when React later rewrites its className (e.g. after a hot reload).
export function useScrollReveal() {
  useEffect(() => {
    const els = document.querySelectorAll('.reveal')
    if (!('IntersectionObserver' in window)) {
      els.forEach((el) => (el.classList.add('is-visible'), el.setAttribute('data-revealed', '')))
      return
    }
    const io = new IntersectionObserver(
      (entries) =>
        entries.forEach((e) => {
          if (e.isIntersecting) {
            e.target.classList.add('is-visible')
            e.target.setAttribute('data-revealed', '')
            io.unobserve(e.target)
          }
        }),
      { threshold: 0.15 },
    )
    els.forEach((el) => io.observe(el))
    return () => io.disconnect()
  }, [])
}
