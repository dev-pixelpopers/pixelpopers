import type { ServiceDetail } from "@/lib/service-content";

/**
 * The "Why us" band (Services → <service> → Why us, tools & stats). It sits in
 * the shared long copy on most service pages; a concept page can place it
 * among its own sections instead (registry `whyUsInConcept`). ServicePageMotion
 * animates it either way (`data-wm="why"`).
 */
export default function WhyUs({ service, className = "" }: { service: ServiceDetail; className?: string }) {
  return (
    <section
      aria-labelledby="why-title"
      data-wm="why"
      className={`grid gap-10 rounded-[clamp(1.5rem,2.1vw,2.5rem)] bg-ink p-[clamp(2rem,5vw,6rem)] text-cream lg:grid-cols-[minmax(0,560fr)_minmax(0,740fr)] lg:gap-24 ${className}`}
    >
      <h2 id="why-title" data-wm="why-text" className="font-display text-h3 leading-[1.15] uppercase">
        {service.whyUs.heading}
      </h2>
      <div className="flex flex-col gap-6 font-copy text-copy leading-[1.67] font-light text-cream/85">
        {service.whyUs.paragraphs.map((p, i) => (
          <p key={i} data-wm="why-text">
            {p}
          </p>
        ))}
      </div>
    </section>
  );
}
