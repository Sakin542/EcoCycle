import { useRef } from 'react'
import { Link } from 'react-router-dom'
import sceneImg from '../assets/cleanup-scene.webp'
import { ArrowRight } from './icons'
import { Highlight, SplitWords } from './AnimatedText'

const points = [
  { title: 'Find a cleanup near you', body: 'Browse local events on the map and register in one tap.' },
  { title: 'Collect, sort, weigh', body: 'Everything gathered is weighed and sent for proper recycling.' },
  { title: 'Earn Eco Points', body: 'Every verified hour of volunteering adds to your rewards.' },
]

// [left %, top %, scale, delay s] — sparkles around the glowing volunteers and the title
const sparkles = [
  [26, 52, 1.2, 0],
  [38, 60, 0.8, 0.6],
  [53, 50, 1, 1.2],
  [69, 56, 1.3, 0.3],
  [30, 12, 0.9, 0.9],
  [70, 14, 1.1, 1.5],
  [84, 40, 0.8, 0.4],
  [11, 36, 0.9, 1.8],
]

// [left %, size px, duration s, delay s]
const leaves = [
  [8, 16, 13, 0],
  [30, 12, 16, 5],
  [62, 14, 15, 2],
  [88, 18, 14, 8],
]

function Butterfly({ className, style, color }) {
  return (
    <svg viewBox="0 0 30 24" className={`butterfly absolute h-6 w-7 ${className}`} style={style} aria-hidden="true">
      <g className="flutter">
        <path d="M15 12C10 2 2 2 3 9c1 5 7 5 12 3z" fill={color} />
        <path d="M15 12c-5 3-10 6-8 10 3 2 7-3 8-10z" fill={color} opacity=".85" />
      </g>
      <g className="flutter flutter-r">
        <path d="M15 12c5-10 13-10 12-3-1 5-7 5-12 3z" fill={color} />
        <path d="M15 12c5 3 10 6 8 10-3 2-7-3-8-10z" fill={color} opacity=".85" />
      </g>
      <path d="M15 7v12" stroke="#3A2A1A" strokeWidth="1.6" strokeLinecap="round" />
    </svg>
  )
}

export default function Community() {
  const frame = useRef(null)

  // gentle parallax: the picture drifts a few pixels toward the pointer
  const onMove = (e) => {
    const el = frame.current
    if (!el) return
    const r = el.getBoundingClientRect()
    el.style.setProperty('--px', `${((e.clientX - r.left) / r.width - 0.5) * -14}px`)
    el.style.setProperty('--py', `${((e.clientY - r.top) / r.height - 0.5) * -10}px`)
  }
  const onLeave = () => {
    frame.current?.style.setProperty('--px', '0px')
    frame.current?.style.setProperty('--py', '0px')
  }

  return (
    <section id="community" className="container-x py-16 sm:py-20">
      <div className="reveal mb-8 text-center">
        <p className="eyebrow">Community &amp; Cleanup</p>
        <h2 className="mt-2 font-serif text-4xl text-forest sm:text-[44px]">
          <SplitWords text="Clean communities start with you" />
        </h2>
        <p className="para mx-auto mt-3 max-w-2xl leading-relaxed text-ink/75">
          Join neighbours, schools and businesses for <Highlight>local cleanup days</Highlight>. Every bag collected is sorted, weighed
          and sent for recycling, and <Highlight delay={0.7}>every volunteer earns rewards</Highlight> for helping.
        </p>
      </div>

      <div className="reveal mx-auto max-w-4xl overflow-hidden rounded-3xl bg-cream shadow-card ring-1 ring-ink/10">
        <div ref={frame} onPointerMove={onMove} onPointerLeave={onLeave} className="scene-frame relative aspect-[1221/686] overflow-hidden">
          {/* picture and its labels move together under the slow zoom / parallax */}
          <div className="scene-img absolute inset-0">
            <img
              src={sceneImg}
              alt="Volunteers in safety vests collecting litter around a pond in a sunny park"
              width="1221"
              height="686"
              loading="lazy"
              className="h-full w-full object-cover"
            />
            <span className="scene-pill absolute left-[4.75%] top-[89.2%] h-[5.4%] w-[26%]">Join a cleanup near you</span>
            <span className="scene-pill absolute left-[78.3%] top-[89.2%] h-[5.4%] w-[16.4%]">Every weekend</span>
          </div>

          {/* sunlight and water light, blended over the painting */}
          <div className="sun-rays pointer-events-none absolute inset-0" aria-hidden="true" />
          <div className="water-shimmer pointer-events-none absolute left-[12%] top-[66%] h-[30%] w-[62%]" aria-hidden="true" />
          <div className="title-glow pointer-events-none absolute left-[28%] top-[10%] h-[30%] w-[44%]" aria-hidden="true" />

          {/* birds crossing the sky */}
          <svg viewBox="0 0 1200 680" className="pointer-events-none absolute inset-0 h-full w-full" aria-hidden="true">
            <g className="birds-fly" fill="none" stroke="#2F4A2A" strokeWidth="2.5" strokeLinecap="round">
              <g transform="translate(300 90)">
                <path className="bird" d="M0 0q8-8 15 0q7-9 16-2" />
              </g>
              <g transform="translate(345 70)">
                <path className="bird" style={{ animationDelay: '.2s' }} d="M0 0q6-6 12 0q6-7 13-2" />
              </g>
              <g transform="translate(330 112)">
                <path className="bird" style={{ animationDelay: '.35s' }} d="M0 0q6-6 11 0q5-7 12-2" />
              </g>
            </g>
          </svg>

          <Butterfly className="butterfly-a" color="#F6A04D" />
          <Butterfly className="butterfly-b" color="#F77FA8" style={{ animationDelay: '-6s' }} />

          {leaves.map(([left, size, dur, delay], i) => (
            <svg
              key={i}
              viewBox="0 0 24 24"
              className="drift pointer-events-none absolute -top-8"
              style={{ left: `${left}%`, width: size, height: size, animationDuration: `${dur}s`, animationDelay: `${delay}s` }}
              aria-hidden="true"
            >
              <path d="M5 21C3 10 10 3 21 3c0 11-7 18-16 18z" fill={i % 2 ? '#9BD35A' : '#5FAE3A'} />
            </svg>
          ))}

          {sparkles.map(([left, top, s, delay], i) => (
            <svg
              key={i}
              viewBox="-12 -12 24 24"
              className="sparkle pointer-events-none absolute h-6 w-6"
              style={{ left: `${left}%`, top: `${top}%`, '--s': s, animationDelay: `${delay}s` }}
              aria-hidden="true"
            >
              <path d="M0-10C1-3 3-1 10 0 3 1 1 3 0 10-1 3-3 1-10 0-3-1-1-3 0-10z" fill="#FFF6A8" />
            </svg>
          ))}
        </div>

        <div className="grid grid-cols-1 gap-5 p-5 sm:grid-cols-3 sm:p-6">
          {points.map(({ title, body }, i) => (
            <div key={title} className="flex gap-4">
              <span className="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-leaf/15 font-serif text-lg text-forest">{i + 1}</span>
              <div>
                <h3 className="font-semibold text-forest">{title}</h3>
                <p className="mt-1 text-sm leading-relaxed text-ink/70">{body}</p>
              </div>
            </div>
          ))}
          <Link to="/register" className="btn-primary group justify-self-center px-6 py-3 text-sm sm:col-span-3">
            Join a cleanup
            <ArrowRight className="h-4 w-4 transition-transform group-hover:translate-x-1" />
          </Link>
        </div>
      </div>
    </section>
  )
}
