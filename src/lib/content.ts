/**
 * The site's content, from the CMS when it's connected and from the built-in
 * data in src/lib otherwise.
 *
 * Set CMS_API_URL (e.g. http://127.0.0.1:8000 locally, the hosted CMS on
 * Vercel) and every page reads its copy, services, case studies, posts and
 * settings from the CMS API. Without it — or whenever the CMS can't be
 * reached — pages render the static content they always have, so the site
 * never breaks because the CMS is down.
 *
 * Each getter returns data in exactly the shapes the components already use
 * (the API serves the frontend's own types; see backend/README.md). A page
 * section the CMS has switched off comes back as `null`, and pages skip it.
 *
 * Caching: in production responses are cached for REVALIDATE_SECONDS and
 * tagged "cms", so saving in the CMS refreshes the site through
 * /api/revalidate. In `next dev` nothing is cached: a CMS save shows on the
 * next refresh.
 */
import "server-only";

import { notFound } from "next/navigation";

import { cache } from "react";

import * as aboutStatic from "@/lib/pages/about";
import * as blogStatic from "@/lib/pages/blog";
import * as contactStatic from "@/lib/pages/contact";
import * as servicesStatic from "@/lib/pages/services";
import * as workStatic from "@/lib/pages/work";
import * as homeStatic from "@/lib/home-content";
import * as siteStatic from "@/lib/site";
import * as siteContent from "@/lib/site-content";
import { serviceDetails as staticServiceDetails, type ServiceDetail } from "@/lib/service-content";
import type { Category, Post, Tone } from "@/lib/pages/blog";
import type { Quote } from "@/lib/pages/services";
import type { Project } from "@/lib/pages/work";
import type { Client, Owner, Project as ShowreelProject, Service } from "@/lib/site-content";

export const CMS_TAG = "cms";
const REVALIDATE_SECONDS = 300;
/**
 * A build fetches many pages at once and must not quietly fall back to static
 * content just because the CMS was slow (`php artisan serve` answers one
 * request at a time), so builds wait longer and retry once; page requests at
 * runtime give up quickly and serve the static content instead.
 */
const IS_BUILD = process.env.NEXT_PHASE === "phase-production-build";
const TIMEOUT_MS = IS_BUILD ? 30000 : 5000;
const ATTEMPTS = IS_BUILD ? 2 : 1;

const API = process.env.CMS_API_URL?.trim().replace(/\/+$/, "") || null;

/**
 * Upload URLs are built from the CMS's own APP_URL, which may say http://
 * while the CMS is served over https://. Browsers block http media on an
 * https site and the image optimiser only accepts the CMS's https address,
 * so links to the CMS are upgraded to match CMS_API_URL.
 */
const CMS_HOST = API?.startsWith("https://") ? API.slice("https://".length) : null;
const secureCmsLinks = (json: string) =>
  CMS_HOST
    ? json.replaceAll(`http://${CMS_HOST}/`, `https://${CMS_HOST}/`).replaceAll(`"http://${CMS_HOST}"`, `"https://${CMS_HOST}"`)
    : json;

/** "unavailable": no CMS configured / unreachable → use static. "missing": the CMS answered 404. */
type Fetched<T> = { ok: true; data: T } | { ok: false; reason: "unavailable" | "missing" };

let warned = false;
/**
 * Set once the CMS has refused a connection (nothing listening — e.g. the
 * local CMS isn't running during `npm run build`). Every later request in
 * this process then uses the built-in content straight away instead of
 * trying again, so the build doesn't fill up with identical "fetch failed"
 * errors. A slow or erroring CMS is still retried as before. On the live
 * site the pause lasts only 30 seconds, so a brief network blip never sticks.
 */
let refusedUntil = 0;
const NOT_LISTENING = new Set(["ECONNREFUSED", "ENOTFOUND", "EAI_AGAIN", "EHOSTUNREACH"]);

async function fromCms<T>(path: string, attempt = 1): Promise<Fetched<T>> {
  if (!API || Date.now() < refusedUntil) return { ok: false, reason: "unavailable" };
  try {
    const res = await fetch(`${API}/api/v1${path}`, {
      headers: { Accept: "application/json" },
      signal: AbortSignal.timeout(TIMEOUT_MS),
      ...(process.env.NODE_ENV === "development"
        ? { cache: "no-store" as const }
        : { next: { revalidate: REVALIDATE_SECONDS, tags: [CMS_TAG] } }),
    });
    if (res.status === 404) return { ok: false, reason: "missing" };
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    const text = await res.text();
    const body = JSON.parse(secureCmsLinks(text)) as { data: T };
    return { ok: true, data: body.data };
  } catch (error) {
    const code = ((error as { cause?: { code?: string } }).cause?.code ?? "") as string;
    const refused = NOT_LISTENING.has(code);
    if (refused) refusedUntil = IS_BUILD ? Infinity : Date.now() + 30_000;
    else if (attempt < ATTEMPTS) return fromCms<T>(path, attempt + 1);
    if (!warned) {
      warned = true;
      console.warn(
        refused
          ? `[cms] Nothing is answering at ${API} (${code}) - is the CMS running? Using the built-in content.`
          : `[cms] ${API} unavailable (${(error as Error).message}) - using built-in content.`,
      );
    }
    return { ok: false, reason: "unavailable" };
  }
}

/** A collection from the CMS, or the static fallback when the CMS can't be reached. */
async function collection<T>(path: string, fallback: T): Promise<T> {
  const res = await fromCms<T>(path);
  return res.ok ? res.data : fallback;
}

/* ───────────────────────────── Pages ───────────────────────────── */

type PageSeo = { title: string | null; description: string | null; ogImage: string | null; robots?: string | null };
type CmsPage = { slug: string; title: string; seo: PageSeo; sections: Record<string, unknown> };

/**
 * A page's sections. From the CMS: each section as stored, `null` if it's
 * switched off. Without the CMS: the static values.
 */
async function pageSections<S extends Record<string, unknown>>(slug: string, fallback: S, fallbackSeo: { title: string; description: string }) {
  const res = await fromCms<CmsPage>(`/pages/${slug}`);
  if (!res.ok) {
    return { fromCms: false, seo: { ...fallbackSeo, ogImage: null as string | null }, sections: fallback as { [K in keyof S]: S[K] | null } };
  }
  const sections = Object.fromEntries(
    Object.keys(fallback).map((key) => [key, key in res.data.sections ? res.data.sections[key] : null]),
  ) as { [K in keyof S]: S[K] | null };
  return {
    fromCms: true,
    seo: {
      title: res.data.seo.title || fallbackSeo.title,
      description: res.data.seo.description || fallbackSeo.description,
      ogImage: res.data.seo.ogImage,
    },
    sections,
  };
}

/* ─────────────────────────── Navigation ─────────────────────────── */

/** A menu item as saved in Settings → Navigation: a page (by address) or a custom link. */
export type NavItem = { page: string | null; url: string | null; label: string | null; pill: string | null; new_tab?: boolean };
/** A link ready to render. */
export type NavLink = { label: string; href: string; pill?: string; newTab?: boolean };

/** The links the menus have always had — used until Settings → Navigation is saved, or without the CMS. */
const DEFAULT_NAV: Record<"main" | "footer", NavItem[]> = {
  main: [
    { page: "home", url: null, label: "Home", pill: null },
    { page: "work", url: null, label: "Work", pill: "{projects}" },
    { page: "services", url: null, label: "Services", pill: null },
    { page: "about", url: null, label: "About", pill: null },
    { page: "blog", url: null, label: "Blog", pill: null },
    { page: "contact", url: null, label: "Contact", pill: null },
  ],
  footer: [
    { page: "work", url: null, label: "Work", pill: null },
    { page: "services", url: null, label: "Services", pill: null },
    { page: "about", url: null, label: "About", pill: null },
    { page: null, url: "/about#studio", label: "Studio", pill: null },
    { page: null, url: "/about#careers", label: "Careers", pill: "We’re hiring" },
    { page: "blog", url: null, label: "Blog", pill: null },
  ],
};

/**
 * The main menu and the footer's Navigation list (Settings → Navigation),
 * resolved to links. Links to pages that are switched off or deleted are
 * left out — so is a custom link into a switched-off page (e.g. /about#studio
 * when About is off). "{projects}" in a badge becomes the number of case studies.
 */
export const getNavigation = cache(async (): Promise<Record<"main" | "footer", NavLink[]>> => {
  const [site, hidden, pagesRes] = await Promise.all([getSite(), getHiddenPages(), fromCms<{ slug: string; title: string }[]>("/pages")]);
  const titles = new Map(pagesRes.ok ? pagesRes.data.map((p) => [p.slug, p.title]) : []);
  const pageHref = (slug: string) => (slug === "home" ? "/" : `/${slug}`);
  const firstSegment = (href: string) => href.split(/[/#?]/)[1] ?? "";

  let projectCount: number | null = null;
  const pill = async (text: string | null) => {
    if (!text) return undefined;
    if (!text.includes("{projects}")) return text;
    projectCount ??= (await getProjects()).length;
    return text.replaceAll("{projects}", String(projectCount));
  };

  const resolve = async (items: NavItem[], isDefault: boolean): Promise<NavLink[]> => {
    const links = await Promise.all(
      items.map(async (item): Promise<NavLink | null> => {
        if (item.page) {
          // Saved menus only link to pages the CMS lists as published; the
          // original links only drop pages switched off in the CMS.
          if (isDefault ? (hidden as readonly string[]).includes(item.page) : pagesRes.ok && !titles.has(item.page)) return null;
          const label = item.label || titles.get(item.page) || item.page;
          return { label, href: pageHref(item.page), pill: await pill(item.pill), newTab: !!item.new_tab };
        }
        if (!item.url || !item.label) return null;
        if (item.url.startsWith("/") && (hidden as readonly string[]).includes(firstSegment(item.url))) return null;
        return { label: item.label, href: item.url, pill: await pill(item.pill), newTab: !!item.new_tab };
      }),
    );
    return links.filter((l): l is NavLink => l !== null);
  };

  return {
    main: await resolve(site.nav_main ?? DEFAULT_NAV.main, !site.nav_main),
    footer: await resolve(site.nav_footer ?? DEFAULT_NAV.footer, !site.nav_footer),
  };
});

/* ─────────────────────────── Custom pages ─────────────────────────── */

/** A page built in the CMS (Pages → New page): its SEO and its sections, in order. */
export type CustomPage = {
  slug: string;
  title: string;
  seo: PageSeo;
  blocks: { key: string; type: string; content: unknown }[];
};

/** A CMS-built page by its address, or null (no such page, a built-in page, or no CMS). */
export const getCustomPage = cache(async (slug: string): Promise<CustomPage | null> => {
  const res = await fromCms<CmsPage & { custom?: boolean; blocks?: CustomPage["blocks"] }>(`/pages/${encodeURIComponent(slug)}`);
  if (!res.ok || !res.data.custom) return null;
  return { slug: res.data.slug, title: res.data.title, seo: res.data.seo, blocks: res.data.blocks ?? [] };
});

/** Every published CMS-built page (for the sitemap and pre-rendering). */
export const getCustomPages = cache(async (): Promise<{ slug: string; title: string; updatedAt?: string }[]> => {
  const list = await collection<{ slug: string; title: string; custom?: boolean; updatedAt?: string }[]>("/pages", []);
  return list.filter((p) => p.custom);
});

/* ─────────────────────────── Collections ─────────────────────────── */

export const getSite = cache(async () => {
  const fallback = {
    site_name: siteStatic.SITE_NAME,
    site_title: siteStatic.SITE_TITLE,
    site_description: siteStatic.SITE_DESCRIPTION,
    // Site settings → SEO defaults → Keywords / Fallback share image.
    site_keywords: null as string | null,
    default_og_image: null as string | null,
    site_url: siteStatic.SITE_URL,
    // Settings → Navigation. Empty = the menus' original links (below).
    nav_main: null as NavItem[] | null,
    nav_footer: null as NavItem[] | null,
    company_email: contactStatic.CONTACT_EMAIL,
    footer_tagline: "A funky creative studio making brands impossible to scroll past - from strategy to the last pixel.",
    availability_label: "Available for new projects" as string | null,
    company_phone: null as string | null,
    // Site settings → Company: the floating “Call now” button (on unless switched off; needs a phone number).
    call_button: true as boolean,
    call_button_label: "Call now" as string | null,
    // Site settings → SEO defaults → Favicon. Empty = the built-in /favicon.ico.
    favicon: null as string | null,
    apple_touch_icon: null as string | null,
    // Real profile URLs come from Site settings → Social. A link with no URL
    // is hidden rather than pointing at a platform's home page.
    social_instagram: null as string | null,
    social_behance: null as string | null,
    social_linkedin: null as string | null,
    social_dribbble: null as string | null,
    social_x: null as string | null,
    social_facebook: null as string | null,
    // Site settings → Analytics. The built-in values are the live ones, so the
    // tags work even before they are entered in the CMS.
    google_tag_manager_id: "GTM-TH5BHPLF" as string | null,
    google_site_verification: "iovpXedxjvgPXgl6_27CWY_2zatebyAcjYZXCfzR8T4" as string | null,
    // Visitor greetings: GIFs uploaded in Site settings → Greetings (emoji badges until then).
    /** Greeting clips play their sound (Site settings → Greetings); on unless switched off. */
    greeting_sound: true as boolean,
    greeting_gif: null as string | null,
    thumbs_gif: null as string | null,
    greeting_gif_home: null as string | null,
    greeting_gif_work: null as string | null,
    greeting_gif_case_study: null as string | null,
    greeting_gif_services: null as string | null,
    greeting_gif_service: null as string | null,
    greeting_gif_about: null as string | null,
    greeting_gif_blog: null as string | null,
    greeting_gif_post: null as string | null,
    greeting_gif_contact: null as string | null,
  };
  const res = await fromCms<Partial<typeof fallback>>("/site");
  if (!res.ok) return fallback;
  // Empty settings keep the built-in value, except the availability badge, which can be cleared to hide it.
  const merged = { ...fallback };
  for (const [key, value] of Object.entries(res.data)) {
    if (key === "call_button") {
      if (value !== null && value !== undefined) merged.call_button = value !== false && String(value) !== "0";
      continue;
    }
    if (key === "greeting_sound") {
      if (value !== null && value !== undefined) merged.greeting_sound = value !== false && String(value) !== "0";
      continue;
    }
    if (key in merged && (value || key === "availability_label")) (merged as Record<string, unknown>)[key] = value || null;
  }
  merged.site_url = merged.site_url.replace(/\/+$/, "");
  return merged;
});

export type SiteSettings = Awaited<ReturnType<typeof getSite>>;

/** The social profiles that have a real URL in Site settings, in display order. */
export function socialLinks(site: SiteSettings): { key: string; label: string; href: string }[] {
  const all = [
    { key: "instagram", label: "Instagram", href: site.social_instagram },
    { key: "behance", label: "Behance", href: site.social_behance },
    { key: "linkedin", label: "LinkedIn", href: site.social_linkedin },
    { key: "dribbble", label: "Dribbble", href: site.social_dribbble },
    { key: "x", label: "X", href: site.social_x },
    { key: "facebook", label: "Facebook", href: site.social_facebook },
  ];
  // A bare platform address (https://behance.net/) isn't a profile: skip it.
  return all.filter((s): s is { key: string; label: string; href: string } => !!s.href && /^https?:\/\/[^/]+\/.+/.test(s.href.trim()));
}

/** A WhatsApp chat link for the studio's phone number, or null when there's no number. */
export function whatsappLink(phone: string | null | undefined): string | null {
  const digits = (phone ?? "").replace(/\D/g, "");
  return digits.length >= 7 ? `https://wa.me/${digits}` : null;
}

/** A code snippet from the CMS (SEO → Scripts & tags). `target` is "*" (every page) or one page's path. */
export type CustomScript = { id: number; target: string; location: "head" | "body"; code: string };

/** Active snippets, in the CMS's order. None without the CMS. */
export const getScripts = cache(() => collection<CustomScript[]>("/scripts", []));

const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

/**
 * Points a link at the company email (Site settings → Company → Email):
 * `mailto:anything@…?subject=…` keeps its subject but goes to `email`.
 * Other links are returned unchanged.
 */
export function withCompanyEmail(href: string, email: string): string {
  const m = /^mailto:([^?]*)(\?.*)?$/i.exec(href.trim());
  return m && email ? `mailto:${email}${m[2] ?? ""}` : href;
}

/** A card or line whose text is just an email address shows the company email instead. */
export function emailText(text: string, email: string): string {
  return email && EMAIL_RE.test(text.trim()) ? email : text;
}

export const getServiceDetails = cache(() => collection<ServiceDetail[]>("/services?full=1", staticServiceDetails));

/** Pages that can be switched off in the CMS (Pages → Published). */
export const TOGGLEABLE_PAGES = ["work", "services", "about", "blog", "contact"] as const;
export type ToggleablePage = (typeof TOGGLEABLE_PAGES)[number];

/**
 * Pages unpublished in the CMS: their links leave the header menu, footer and
 * sitemap, and the page itself is a 404. Without a CMS connection nothing is hidden.
 */
export const getHiddenPages = cache(async (): Promise<ToggleablePage[]> => {
  const res = await fromCms<{ slug: string }[]>("/pages");
  if (!res.ok) return [];
  const published = new Set(res.data.map((p) => p.slug));
  return TOGGLEABLE_PAGES.filter((slug) => !published.has(slug));
});

/** Ends the request with a 404 when the CMS has the page switched off. */
export async function assertPagePublished(slug: ToggleablePage) {
  if ((await getHiddenPages()).includes(slug)) notFound();
}

/** Name + page of every published service, in the CMS's order (the footer's Services menu). */
export const getServiceLinks = cache(async (): Promise<{ label: string; href: string }[]> => {
  const list = await collection<{ slug: string; name: string }[]>("/services", staticServiceDetails);
  return list.map((s) => ({ label: s.name, href: `/services/${s.slug}` }));
});

export const getServiceDetail = cache(async (slug: string): Promise<ServiceDetail | null> => {
  const res = await fromCms<ServiceDetail>(`/services/${slug}`);
  if (res.ok) return res.data;
  return res.reason === "missing" ? null : (staticServiceDetails.find((s) => s.slug === slug) ?? null);
});

/** The home page's giant-letter tiles. */
export const getServiceTiles = cache(async (): Promise<Service[]> => {
  const res = await fromCms<{ tile: Service | null }[]>("/services");
  if (!res.ok) return siteContent.services;
  return res.data.map((s) => s.tile).filter((t): t is Service => t !== null);
});

export const getProjects = cache(() => collection<Project[]>("/projects?full=1", workStatic.projects));

export const getProject = cache(async (slug: string): Promise<{ project: Project; next: Project } | null> => {
  const res = await fromCms<Project & { next: Project }>(`/projects/${slug}`);
  if (res.ok) {
    const { next, ...project } = res.data;
    return { project, next };
  }
  if (res.reason === "missing") return null;
  const project = workStatic.getProject(slug);
  return project ? { project, next: workStatic.getNextProject(slug) } : null;
});

export const getShowreel = cache(() => collection<ShowreelProject[]>("/showreel", siteContent.projects));
export const getClients = cache(() => collection<Client[]>("/clients", siteContent.clients));

/** A review / award badge in the footer (Content → Footer badges). No image = a text pill. */
export type FooterBadge = { id: number; name: string; image: string | null; url: string | null; height: number; newTab: boolean };

/** Footer badges, in order. Without the CMS there are none (a badge needs its real link). */
export const getFooterBadges = cache(() => collection<FooterBadge[]>("/footer-badges", []));

type CmsTeamMember = Owner & { bio: { short: string | null; long: string | null } };

export const getTeam = cache(async () => {
  const res = await fromCms<CmsTeamMember[]>("/team");
  if (!res.ok) return { owners: siteContent.owners, bios: blogStatic.authorBios as Record<string, { short: string; long: string }> };
  return {
    owners: res.data.map((m): Owner => ({ name: m.name, role: m.role, avatar: m.avatar, accent: m.accent, rotate: m.rotate })),
    bios: Object.fromEntries(res.data.map((m) => [m.name, { short: m.bio.short ?? "", long: m.bio.long ?? "" }])),
  };
});

type CmsQuote = { quote: string; role: string; company: string; initial: string; tone: string };

/** Card colours for each testimonial tone (the classes the static quotes used). */
const QUOTE_TONES: Record<string, Pick<Quote, "card" | "mark" | "avatar">> = {
  blush: { card: "bg-white text-ink", mark: "text-blush-ink", avatar: "bg-blush text-white" },
  grape: { card: "bg-grape text-white", mark: "text-sunbeam", avatar: "bg-sunbeam text-ink" },
  lagoon: { card: "bg-white text-ink", mark: "text-lagoon", avatar: "bg-lagoon text-white" },
  sunbeam: { card: "bg-sunbeam text-ink", mark: "text-grape", avatar: "bg-grape text-white" },
  lav: { card: "bg-white text-ink", mark: "text-grape", avatar: "bg-lav text-ink" },
};

/**
 * Testimonials laid out like `layout` (one page's static quotes): each card
 * keeps that page's tilt and offset for its position, the CMS supplies the
 * quote and its colour.
 */
export const getQuotes = cache(async (layout: readonly Quote[]): Promise<Quote[]> => {
  const res = await fromCms<CmsQuote[]>("/testimonials");
  if (!res.ok) return [...layout];
  return res.data.map((q, i) => {
    const slot = layout[i % layout.length];
    return { quote: q.quote, role: q.role, company: q.company, initial: q.initial, tilt: slot?.tilt ?? "", offset: slot?.offset ?? "", ...(QUOTE_TONES[q.tone] ?? QUOTE_TONES.blush) };
  });
});

/* ───────────────────────────── Blog ───────────────────────────── */

type CmsPost = Post & { categoryTone?: Tone; authorBio?: unknown; related?: Post[]; seo?: unknown; updatedAt?: string };

/** Used for a post saved without a cover image (the cover is optional in the CMS). */
const FALLBACK_COVER: Post["cover"] = { src: "/assets/inner/laptop-blog.webp", alt: "", width: 736, height: 841 };

/**
 * Fills in what the CMS lets an editor leave empty — cover (or its size),
 * author, excerpt, description, tags, read time — so a post saved with only
 * the required fields renders instead of crashing the blog pages (a crash
 * there fails the build / keeps the old page live, so the post never shows).
 */
function completePost<P extends Post>(p: P): P {
  const cover = p.cover?.src
    ? { ...p.cover, alt: p.cover.alt ?? "", width: Number(p.cover.width) || 1600, height: Number(p.cover.height) || 900 }
    : FALLBACK_COVER;
  return {
    ...p,
    cover,
    author: p.author ?? "",
    category: p.category ?? "",
    excerpt: p.excerpt ?? p.description ?? "",
    description: p.description ?? p.excerpt ?? "",
    tags: p.tags ?? [],
    readTime: p.readTime || 5,
    date: p.date ?? new Date().toISOString().slice(0, 10),
    body: p.body ?? [],
    comments: p.comments ?? [],
  };
}

export const getPosts = cache(async () => (await collection<Post[]>("/posts", blogStatic.posts)).map(completePost));

/**
 * The posts for /sitemap.xml. Like getPosts, but when the CMS is configured
 * and doesn't answer on the live site, it throws instead of falling back to
 * the built-in posts — crawlers get an error and retry later rather than a
 * sitemap listing the old built-in slugs. (Rare: the cached CMS response is
 * normally served while a fresh one is fetched.)
 */
export const getSitemapPosts = cache(async (): Promise<Post[]> => {
  const res = await fromCms<Post[]>("/posts");
  if (res.ok) return res.data.map(completePost);
  if (API && !IS_BUILD) throw new Error("[cms] posts unavailable, keeping the previous sitemap");
  return blogStatic.posts;
});

export const getPost = cache(async (slug: string): Promise<{ post: Post; related: Post[] } | null> => {
  const res = await fromCms<CmsPost>(`/posts/${slug}`);
  if (res.ok) {
    const { related = [], ...post } = res.data;
    return { post: completePost(post as Post), related: related.map(completePost) };
  }
  if (res.reason === "missing") return null;
  const post = blogStatic.getPost(slug);
  return post ? { post, related: blogStatic.relatedPosts(post) } : null;
});

export const getCategories = cache(async (): Promise<{ categories: Category[]; categoryTone: Record<string, Tone> }> => {
  const res = await fromCms<{ name: Category; tone: Tone }[]>("/post-categories");
  if (!res.ok) return { categories: blogStatic.categories, categoryTone: blogStatic.categoryTone };
  return {
    categories: res.data.map((c) => c.name),
    categoryTone: Object.fromEntries(res.data.map((c) => [c.name, c.tone])),
  };
});

/* ───────────────────────────── Pages ───────────────────────────── */

export const getHome = cache(async () => {
  const site = await getSite();
  const page = await pageSections(
    "home",
    {
      hero: homeStatic.homeHero,
      studio: homeStatic.homeStudio,
      agency: homeStatic.homeAgency,
      contact: homeStatic.homeContact,
      leadership: homeStatic.homeLeadership,
      blog: homeStatic.homeBlog,
    },
    // Home's own tags (Pages → Home → Search & sharing) win; an empty field
    // falls back to Site settings → SEO defaults, then the built-in text.
    { title: site.site_title, description: site.site_description },
  );
  return page;
});

export const getAbout = cache(() =>
  pageSections(
    "about",
    {
      hero: aboutStatic.aboutHero,
      story: aboutStatic.aboutStory,
      full_story: aboutStatic.fullStory,
      values: { items: aboutStatic.values },
      in_practice: aboutStatic.inPractice,
      how_we_work: aboutStatic.howWeWork,
      audience: aboutStatic.audience,
      journey: aboutStatic.journey,
      testimonials: { eyebrow: aboutStatic.testimonials.eyebrow, heading: aboutStatic.testimonials.heading },
      perks: aboutStatic.perks,
      hiring: aboutStatic.hiring,
      cta: aboutStatic.aboutCta,
    },
    aboutStatic.aboutMeta,
  ),
);

export const getServicesPage = cache(() =>
  pageSections(
    "services",
    {
      hero: servicesStatic.servicesHero,
      intro: servicesStatic.servicesIntro,
      rows: { items: servicesStatic.serviceRows },
      marquee: servicesStatic.marquee,
      explained: servicesStatic.explained,
      faq: servicesStatic.servicesFaq,
      comparison: servicesStatic.comparison,
      industries: servicesStatic.industries,
      models: servicesStatic.models,
      stats: { items: servicesStatic.servicesStats },
      testimonials: { eyebrow: servicesStatic.servicesTestimonials.eyebrow, heading: servicesStatic.servicesTestimonials.heading },
      cta: servicesStatic.servicesCta,
    },
    servicesStatic.servicesMeta,
  ),
);

export const getWorkPage = cache(() =>
  pageSections(
    "work",
    {
      hero: workStatic.workHero,
      filters: { items: workStatic.filters },
      intro: workStatic.workIntro,
      clients: { eyebrow: "The agency", heading: "Brands we’ve popped" },
      impact: workStatic.impact,
      testimonials: { eyebrow: workStatic.workTestimonials.eyebrow, heading: workStatic.workTestimonials.heading },
      teasers: workStatic.teasers,
      marquees: workStatic.marquees,
      cta: workStatic.workCta,
    },
    workStatic.workMeta,
  ),
);

export const getContactPage = cache(() =>
  pageSections(
    "contact",
    {
      hero: contactStatic.contactHero,
      info: contactStatic.contactInfo,
      form: contactStatic.contactForm,
      next_steps: contactStatic.nextSteps,
      channels: contactStatic.channels,
      chat_faq: contactStatic.chatFaq,
      after_send: contactStatic.afterSend,
      where_when: contactStatic.whereWhen,
      testimonials: { eyebrow: contactStatic.contactTestimonials.eyebrow, heading: contactStatic.contactTestimonials.heading },
    },
    contactStatic.contactMeta,
  ),
);

export const getBlogPage = cache(() =>
  pageSections(
    "blog",
    {
      hero: blogStatic.blogHero,
      journal_intro: blogStatic.journalIntro,
      start_here: blogStatic.startHere,
      popular: { slugs: blogStatic.popularSlugs },
      topics: { items: blogStatic.topics },
      resources: { items: blogStatic.resources },
      trending_tags: { items: blogStatic.trendingTags },
      newsletter: blogStatic.newsletter,
    },
    blogStatic.blogMeta,
  ),
);

/**
 * Forwards a form submission to the CMS (used by the /api/forms/* route
 * handlers, so browsers never call the CMS directly). Returns the CMS's
 * status and JSON body, or null when the CMS isn't configured or reachable.
 */
export async function postToCms(path: string, payload: unknown, clientIp?: string | null) {
  if (!API) return null;
  try {
    const res = await fetch(`${API}/api/v1${path}`, {
      method: "POST",
      headers: {
        Accept: "application/json",
        "Content-Type": "application/json",
        // The CMS only trusts the visitor's address when it comes with the
        // shared secret — otherwise every visitor would share one spam limit.
        ...(clientIp ? { "X-Visitor-Ip": clientIp } : {}),
        ...(process.env.REVALIDATE_SECRET ? { "X-Site-Key": process.env.REVALIDATE_SECRET } : {}),
      },
      body: JSON.stringify(payload),
      cache: "no-store",
      // A visitor waits on this, but giving up early is worse: the CMS may
      // still save it while the page says it failed (and offers email instead).
      signal: AbortSignal.timeout(25000),
    });
    return { status: res.status, body: (await res.json().catch(() => ({}))) as { message?: string; errors?: Record<string, string[]> } };
  } catch {
    return null;
  }
}
