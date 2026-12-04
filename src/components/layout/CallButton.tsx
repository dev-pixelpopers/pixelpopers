/**
 * The floating “Call now” button on every page (Site settings → Company:
 * Phone, plus the button's switch and text). It dials the company phone and
 * hides itself while there's no number. Bottom-left, so it never sits on the
 * chat launcher (bottom-right); on phones it shrinks to a round icon.
 */
export default function CallButton({ phone, label = "Call now" }: { phone: string | null | undefined; label?: string | null }) {
  const number = (phone ?? "").trim();
  // tel: links take digits and a leading +; spaces, dashes and brackets are dropped.
  const dial = number.replace(/(?!^\+)[^\d]/g, "");
  if (dial.replace(/\D/g, "").length < 5) return null;
  const text = label?.trim() || "Call now";

  return (
    <a
      href={`tel:${dial}`}
      aria-label={`${text}: ${number}`}
      className="group fixed bottom-[clamp(0.75rem,2vw,2rem)] left-[clamp(0.75rem,2vw,2rem)] z-[140] flex h-16 items-center gap-3 rounded-full bg-grape pr-0 pl-0 font-display text-[0.9375rem] leading-none text-white uppercase shadow-[0_16px_40px_rgb(106_75_151/0.45)] transition-transform duration-300 hover:-translate-y-1 focus-visible:outline-4 focus-visible:outline-offset-4 focus-visible:outline-sunbeam sm:pr-7"
    >
      <span className="relative grid size-16 shrink-0 place-items-center rounded-full bg-blush">
        {/* Soft ring that keeps inviting a tap (still under reduced motion). */}
        <span aria-hidden className="absolute inset-0 rounded-full bg-blush/60 motion-safe:animate-ping" />
        <svg aria-hidden viewBox="0 0 24 24" className="relative size-7 fill-white transition-transform duration-300 group-hover:rotate-[-12deg]">
          <path d="M6.6 10.8a15.1 15.1 0 0 0 6.6 6.6l2.2-2.2a1 1 0 0 1 1-.25 11.4 11.4 0 0 0 3.6.57 1 1 0 0 1 1 1V20a1 1 0 0 1-1 1A17 17 0 0 1 3 4a1 1 0 0 1 1-1h3.5a1 1 0 0 1 1 1c0 1.25.2 2.45.57 3.57a1 1 0 0 1-.25 1z" />
        </svg>
      </span>
      <span className="hidden sm:inline">{text}</span>
    </a>
  );
}
