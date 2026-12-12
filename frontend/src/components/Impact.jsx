import { Link } from 'react-router-dom'
import { ArrowRight, Sprig } from './icons'
import goGreenImg from '../assets/go-green-girl.webp'
import { SplitWords } from './AnimatedText'

const glyph = { fill: 'none', stroke: 'currentColor', strokeWidth: 1.9, strokeLinecap: 'round', strokeLinejoin: 'round' }

const pillars = [
  {
    title: 'Track pickups',
    body: 'Live status for every collection',
    icon: <path d="M12 21s-7-6.2-7-11.5A7 7 0 0119 9.5C19 14.8 12 21 12 21zM12 12a2.5 2.5 0 100-5 2.5 2.5 0 000 5z" />,
  },
  {
    title: 'Recycle more',
    body: 'Sort right and earn Eco Points',
    icon: <path d="M7 19H4.8a1.8 1.8 0 01-1.6-2.7L5.2 13M11 19h8.2a1.8 1.8 0 001.6-2.7l-1.2-2M14 16l-3 3 3 3M8.3 7.8l2.1-3.5a1.8 1.8 0 013.1 0l1.3 2.2M13.7 4.1L18 6.3l-1.2 4M8.6 13.1l-3.4-1.5-1.6 4" />,
  },
  {
    title: 'Cut carbon',
    body: 'See the footprint you avoid',
    icon: <path d="M5 21C3 10 10 3 21 3c0 11-7 18-16 18zM5 21l9-9" />,
  },
]

export default function Impact() {
  return (
    <div id="impact" className="reveal relative flex items-end [transition-delay:150ms]">
      <div className="relative flex-1 px-3 py-10 sm:px-6">
        {/* painted brush backdrop */}
        <svg viewBox="0 0 460 300" preserveAspectRatio="none" className="impact-brush absolute inset-0 h-full w-full" aria-hidden="true">
          <path
            d="M24 52C70 14 170 22 260 16s170 6 186 46c16 42-4 90 2 136 6 46-30 84-110 88S120 292 64 276 4 232 10 176 -6 82 24 52z"
            fill="#DCE5CC"
            opacity=".85"
          />
        </svg>
        <div className="absolute left-4 top-3 -rotate-12">
          <Sprig className="h-10 w-8 animate-sway opacity-80" />
        </div>
        <div className="absolute right-6 top-8 rotate-12">
          <Sprig className="h-12 w-10 animate-sway opacity-80 [animation-delay:-2.5s]" />
        </div>
        <div className="relative text-center">
          <h2 className="whitespace-nowrap font-serif text-[28px] leading-tight text-forest sm:text-[36px]">
            <SplitWords text="Together we can" />
            <br />
            <SplitWords text="make a difference" delay={0.21} />
          </h2>
          <ul className="mt-6 grid grid-cols-3 divide-x divide-ink/15">
            {pillars.map(({ title, body, icon }, i) => (
              <li key={title} className="impact-pillar group px-2 sm:px-3" style={{ '--i': i }}>
                <span className="impact-badge mx-auto grid h-11 w-11 place-items-center rounded-full bg-cream text-forest ring-1 ring-forest/15 transition duration-300 group-hover:-translate-y-1 group-hover:bg-forest group-hover:text-white">
                  <svg viewBox="0 0 24 24" className={`h-5 w-5 impact-icon-${i}`} aria-hidden="true" {...glyph}>
                    {icon}
                  </svg>
                </span>
                <p className="mt-2 text-sm font-semibold text-forest">{title}</p>
                <p className="mt-0.5 text-xs leading-snug text-ink/65">{body}</p>
              </li>
            ))}
          </ul>
          <Link to="/register" className="impact-cta btn-primary group mt-6 px-6 py-3 text-sm">
            Join the movement
            <ArrowRight className="impact-cta-arrow h-4 w-4" />
          </Link>
        </div>
      </div>
      <img
        src={goGreenImg}
        alt="A girl in gardening gloves holding a Go Green sign in a sunny park"
        width="440"
        height="647"
        loading="lazy"
        className="impact-girl -ml-4 hidden w-36 shrink-0 drop-shadow-md sm:block lg:w-28 xl:w-40"
      />
    </div>
  )
}
