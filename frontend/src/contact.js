// "Contact" lands on the footer's email box (present on every page): scroll to it, flash it, put the cursor in it.
export function goToContact() {
  // Wait a tick so this runs after any page's own "scroll to top on open" effect.
  setTimeout(() => {
    const block = document.getElementById('contact')
    if (!block) return
    const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches
    block.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'center' })

    const box = block.querySelector('form, .subscribed')
    if (box) {
      box.classList.remove('contact-flash')
      void box.offsetWidth // restart the animation if it is clicked twice
      box.classList.add('contact-flash')
    }
    // focus once the smooth scroll has mostly finished, without jumping the page again
    setTimeout(() => document.getElementById('newsletter')?.focus({ preventScroll: true }), 600)
  }, 50)
}
