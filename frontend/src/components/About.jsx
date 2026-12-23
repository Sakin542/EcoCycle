import { Sprig } from './icons'
import { Highlight, SplitWords } from './AnimatedText'

const lifecycle = ['Reported', 'Collected', 'Sorted', 'Recycled', 'Reused', 'Recovered', 'Monitored']

const problems = [
  { title: 'Overflowing bins', body: 'Poor sanitation and wasted collection trips when nobody knows a bin is full.' },
  { title: 'Illegal dumping', body: 'Litter hotspots grow because reporting is slow, manual and hard to follow up.' },
  { title: 'Lost materials', body: 'Without sorting and recycler coordination, recoverable materials end up in landfill.' },
]

export default function About() {
  return (
    <section id="about" className="container-x py-16 sm:py-20">
      <div className="grid grid-cols-1 gap-12 lg:grid-cols-2 lg:gap-16">
        <div className="reveal">
          <p className="eyebrow">About EcoCycle</p>
          <h2 className="mt-3 font-serif text-4xl leading-tight text-forest sm:text-[44px]">
            <SplitWords text="From waste management" />
            <br className="hidden sm:block" /> <SplitWords text="to resource management" delay={0.21} />
          </h2>
          <p className="para drop-cap mt-6 text-[17px] leading-relaxed text-ink/80">
            EcoCycle is a unified environmental platform that connects{' '}
            <Highlight>citizens, collectors, recyclers, businesses and municipalities</Highlight> to manage the complete waste lifecycle
            in one place.
          </p>
          <p className="para mt-4 leading-relaxed text-ink/75">
            Instead of treating waste as a simple collection problem, we treat it as a <Highlight delay={0.7}>data-driven journey</Highlight>.
            Every report, pickup and recycling transaction is tracked, so communities can see exactly where their waste goes and how
            much of it comes back as a useful resource.
          </p>
          <p className="para mt-4 leading-relaxed text-ink/75">
            Using AI, smart bins, live maps and real-time analytics, EcoCycle helps cities collect smarter, helps recyclers find the
            materials they need, and <Highlight delay={0.9}>rewards every household</Highlight> that does its part.
          </p>

          <ol className="mt-8 flex flex-wrap items-center gap-2" aria-label="The EcoCycle waste lifecycle">
            {lifecycle.map((step, i) => (
              <li key={step} className="flex items-center gap-2">
                <span className="rounded-full bg-sage-100 px-3 py-1.5 text-xs font-semibold text-forest ring-1 ring-forest/10">{step}</span>
                {i < lifecycle.length - 1 && <span className="text-forest/40">→</span>}
              </li>
            ))}
          </ol>
        </div>

        <div className="reveal relative [transition-delay:120ms]">
          <Sprig className="absolute -top-4 right-2 h-14 w-12 rotate-12" />
          <div className="rounded-2xl bg-forest p-7 text-white shadow-card sm:p-9">
            <p className="eyebrow !text-sage-400">The problem we're solving</p>
            <p className="mt-4 font-serif text-2xl leading-snug sm:text-[28px]">
              Phone calls, paper records and fixed routes can't keep up with how much waste our communities create.
            </p>
            <ul className="mt-7 space-y-5">
              {problems.map(({ title, body }) => (
                <li key={title} className="flex gap-4">
                  <span className="mt-1.5 h-2.5 w-2.5 shrink-0 rounded-full bg-leaf ring-4 ring-leaf/20" />
                  <div>
                    <h3 className="font-semibold">{title}</h3>
                    <p className="mt-1 text-sm leading-relaxed text-white/70">{body}</p>
                  </div>
                </li>
              ))}
            </ul>
            <p className="mt-7 border-t border-white/15 pt-5 text-sm leading-relaxed text-white/80">
              EcoCycle replaces that fragmented process with one connected flow: digital report, AI classification, smart assignment,
              optimized route, verified collection and full lifecycle tracking.
            </p>
          </div>
        </div>
      </div>
    </section>
  )
}
