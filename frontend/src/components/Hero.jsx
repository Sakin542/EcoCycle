import { Link, useNavigate } from 'react-router-dom'
import { useAuth } from '../auth'
import { ArrowRight, Sprig } from './icons'
import BinShowcase from './BinShowcase'
import { Highlight, Typewriter } from './AnimatedText'

// typed one after another under the headline (kept outside the component so the effect doesn't restart)
const typedWords = ['reduce waste', 'recycle smarter', 'reuse more', 'restore our planet']

// [left %, size px, duration s, delay s] for the leaves drifting down behind the hero
const drifting = [
  [6, 18, 14, 0],
  [22, 12, 18, 4],
  [41, 16, 16, 8],
  [58, 10, 20, 2],
  [72, 20, 15, 6],
  [86, 14, 19, 10],
  [94, 11, 17, 3],
]

function FloatingLeaves() {
  return (
    <div className="pointer-events-none absolute inset-0 overflow-hidden" aria-hidden="true">
      {drifting.map(([left, size, dur, delay], i) => (
        <svg
          key={i}
          viewBox="0 0 24 24"
          className="drift absolute -top-10"
          style={{ left: `${left}%`, width: size, height: size, animationDuration: `${dur}s`, animationDelay: `${delay}s` }}
        >
          <path d="M5 21C3 10 10 3 21 3c0 11-7 18-16 18z" fill={i % 2 ? '#8FB07A' : '#5C8A4E'} />
        </svg>
      ))}
    </div>
  )
}

// --intro is set while the splash screen plays so these start once it fades
const delay = (s) => ({ animationDelay: `calc(var(--intro, 0s) + ${s}s)` })

export default function Hero() {
  const { user, signOut } = useAuth()
  const navigate = useNavigate()
  const onSignOut = async () => {
    await signOut()
    navigate('/')
  }

  return (
    <section id="home" className="relative overflow-hidden">
      <FloatingLeaves />
      <div className="container-x relative grid grid-cols-1 items-center gap-10 pb-10 pt-10 sm:pt-14 lg:grid-cols-[1fr_1.15fr] lg:gap-6 lg:pb-6">
        <div className="relative z-10">
          <p className="rise eyebrow flex items-center gap-3" style={delay(0.2)}>
            Cleaner Today
            <ArrowRight className="h-3 w-3" />
            Greener Tomorrow
          </p>
          <h1 className="mt-4 font-serif text-[44px] leading-[1.02] tracking-tight text-forest sm:text-6xl lg:text-[68px]">
            <span className="rise block" style={delay(0.35)}>
              Small Actions
            </span>
            <span className="rise block" style={delay(0.5)}>
              Make a{' '}
              <span className="relative inline-block">
                Big Impact
                <svg viewBox="0 0 300 20" preserveAspectRatio="none" className="absolute -bottom-2 left-0 h-3 w-full" aria-hidden="true">
                  <path className="draw-line" d="M4 14C70 4 150 2 296 10" fill="none" stroke="#22A045" strokeWidth="5" strokeLinecap="round" />
                </svg>
              </span>
            </span>
          </h1>
          <p className="rise mt-5 font-hand text-[28px] leading-tight text-ink/70 sm:text-[32px]" style={delay(0.6)}>
            Together, let&apos;s{' '}
            <Typewriter words={typedWords} startDelay={1400} className="text-[#2E7D3E]" />
          </p>
          <p className="rise mt-4 max-w-md text-[17px] leading-relaxed text-ink/80" style={delay(0.7)}>
            EcoCycle is a smart <Highlight delay={1.6} afterIntro>waste management</Highlight> platform that connects you with
            recycling services, helps you reduce waste and builds a cleaner, greener community.
          </p>
          <div className="rise mt-8 flex flex-wrap gap-4" style={delay(0.8)}>
            {/* signed in: go to the dashboard and offer Log out instead of Log in */}
            <Link to={user ? '/dashboard' : '/register'} className="btn-primary group px-7 py-4 text-base">
              Start Recycling
              <ArrowRight className="h-5 w-5 transition-transform group-hover:translate-x-1" />
            </Link>
            {user ? (
              <button type="button" onClick={onSignOut} className="btn-outline px-7 py-4 text-sm">
                Log out
              </button>
            ) : (
              <Link to="/login" className="btn-outline px-7 py-4 text-sm">
                Log in
              </Link>
            )}
          </div>
          <Sprig className="absolute -right-2 top-6 hidden h-20 w-16 rotate-12 animate-sway sm:block lg:right-4" />
        </div>

        <div className="rise relative" style={delay(0.2)}>
          <BinShowcase />
          <p
            className="pointer-events-none absolute right-0 top-2 hidden rotate-[-12deg] font-hand text-4xl leading-[1.05] text-forest xl:-right-10 xl:block"
            aria-hidden="true"
          >
            <span className="rise block" style={delay(1.4)}>
              Reduce
            </span>
            <span className="rise ml-3 block" style={delay(1.6)}>
              Reuse
            </span>
            <span className="rise ml-6 block" style={delay(1.8)}>
              Recycle
            </span>
          </p>
          <Sprig className="absolute -bottom-2 right-2 hidden h-16 w-12 -rotate-12 xl:block" />
        </div>
      </div>
    </section>
  )
}
