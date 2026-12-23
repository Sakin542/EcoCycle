import { useEffect } from 'react'
import { useLocation } from 'react-router-dom'
import Hero from '../components/Hero'
import Categories from '../components/Categories'
import Services from '../components/Services'
import About from '../components/About'
import HowItWorks from '../components/HowItWorks'
import Impact from '../components/Impact'
import Features from '../components/Features'
import Vision from '../components/Vision'
import Community from '../components/Community'
import Tips from '../components/Tips'
import { Marquee } from '../components/AnimatedText'
import { useScrollReveal } from '../hooks'

const ribbon = ['Reduce', 'Reuse', 'Recycle', 'Restore', 'Report waste', 'Earn Eco Points', 'Join a cleanup']

export default function Home() {
  const { hash, key } = useLocation()
  useScrollReveal()

  // Scroll to the section named in the URL hash (e.g. /#services) after every navigation.
  // `key` changes on each click, so re-clicking the same link (or the logo) still scrolls.
  useEffect(() => {
    if (hash === '#contact') return // handled by the navbar on every page
    const target = hash && hash !== '#home' ? document.querySelector(hash) : null
    if (target) target.scrollIntoView({ behavior: 'smooth' })
    else window.scrollTo({ top: 0, behavior: 'smooth' })
  }, [hash, key])

  return (
    <main>
      <Hero />
      <Categories />
      <Services />
      <About />
      <section className="container-x grid grid-cols-1 items-center gap-12 py-14 lg:grid-cols-[1.1fr_1fr] lg:gap-6">
        <HowItWorks />
        <Impact />
      </section>
      <Features />
      <Marquee items={ribbon} />
      <Community />
      <Vision />
      <Tips />
    </main>
  )
}
