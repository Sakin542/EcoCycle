import { ArrowRight, Bins, CalendarCheck, Truck } from './icons'
import { SplitWords } from './AnimatedText'

const steps = [
  { icon: Bins, title: 'Sort Your Waste', body: 'Separate your waste into different categories.' },
  { icon: CalendarCheck, title: 'Schedule Pickup', body: 'Choose a date and time that works for you.' },
  { icon: Truck, title: 'Track & Make an Impact', body: 'Follow your pickup status and see your environmental impact.' },
]

export default function HowItWorks() {
  return (
    // `hiw` scopes the step animations in index.css; they start when `.reveal` becomes visible
    <div id="how-it-works" className="reveal hiw">
      <h2 className="font-serif text-4xl text-forest sm:text-[44px]">
        <SplitWords text="How It Works" />
      </h2>
      <p className="eyebrow mt-1">It's simple. Just 3 steps.</p>

      <ol className="mt-8 grid grid-cols-1 gap-10 sm:grid-cols-3 sm:gap-4">
        {steps.map(({ icon: Icon, title, body }, i) => (
          <li key={title} className="hiw-step group relative flex flex-col items-center text-center" style={{ '--i': i }}>
            <span className="hiw-num absolute left-0 top-0 grid h-8 w-8 place-items-center rounded-full bg-forest text-sm font-bold text-white sm:-left-1">
              {i + 1}
            </span>
            <div className="grid h-20 place-items-center">
              <div className={i === 2 ? 'drive' : ''}>
                <Icon className="h-14 w-auto transition-transform duration-300 group-hover:-translate-y-1 group-hover:rotate-[-3deg]" />
              </div>
            </div>
            <h3 className="mt-3 text-[17px] font-semibold text-forest">{title}</h3>
            <p className="mt-2 max-w-[200px] text-sm leading-relaxed text-ink/70">{body}</p>
            {i < steps.length - 1 && (
              <ArrowRight className="hiw-arrow absolute -right-4 top-9 hidden h-5 w-5 text-forest sm:block" />
            )}
          </li>
        ))}
      </ol>
    </div>
  )
}
