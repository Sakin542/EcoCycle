import { Link } from 'react-router-dom'
import { ArrowRight, Sprig } from './icons'
import { Highlight, SplitWords } from './AnimatedText'

const roles = [
  { title: 'For citizens', body: 'Report waste, book pickups, deposit recyclables and earn rewards for every verified action.' },
  { title: 'For collectors', body: 'Get assigned jobs, follow optimized routes and confirm pickups with QR scans and photo proof.' },
  { title: 'For cities & businesses', body: 'Monitor operations, track sustainability goals and publish clear impact reports.' },
]

export default function Vision() {
  return (
    <section id="vision" className="container-x py-16 sm:py-20">
      <div className="grid grid-cols-1 gap-12 lg:grid-cols-[1fr_1.1fr] lg:items-center">
        <div className="reveal relative">
          <Sprig className="absolute -left-2 -top-8 h-14 w-12 -rotate-12" />
          <blockquote className="font-serif text-3xl leading-snug text-forest sm:text-4xl">
            <span className="quote-mark ml-10 mt-4" aria-hidden="true">
              “
            </span>
            <SplitWords text="Waste isn't something to throw away. It's a resource waiting for its next life." delay={0.4} stagger={0.05} />
          </blockquote>
          <p className="para mt-6 leading-relaxed text-ink/75">
            Our vision is a world where <Highlight delay={1.1}>nothing is wasted</Highlight>: where every bottle, box and banana peel
            is sorted, collected and transformed into something new, and where the data behind it helps communities make smarter
            decisions every day.
          </p>
          <p className="para mt-4 leading-relaxed text-ink/75">
            Whether you are a household, a school, a business or a city, EcoCycle gives you the tools to play your part, and shows
            you <Highlight delay={1.3}>the difference it makes</Highlight>.
          </p>
          <Link to="/register" className="btn-primary group mt-8 px-7 py-4 text-base">
            Join EcoCycle
            <ArrowRight className="h-5 w-5 transition-transform group-hover:translate-x-1" />
          </Link>
        </div>

        <ul className="grid gap-4">
          {roles.map(({ title, body }, i) => (
            <li
              key={title}
              className="reveal flex gap-5 rounded-xl bg-sage-100 p-6 ring-1 ring-ink/5"
              style={{ transitionDelay: `${i * 90}ms` }}
            >
              <span className="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-forest font-serif text-lg text-white">{i + 1}</span>
              <div>
                <h3 className="text-lg font-semibold text-forest">{title}</h3>
                <p className="mt-1 text-sm leading-relaxed text-ink/75">{body}</p>
              </div>
            </li>
          ))}
        </ul>
      </div>
    </section>
  )
}
