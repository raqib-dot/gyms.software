import { t } from '../marketing-i18n/translate';
import React, { useState } from 'react';
import {
    Activity, ArrowRight, Bike, CalendarCheck, Check, ChevronLeft, ChevronRight,
    CreditCard, Dumbbell, HeartPulse, LayoutGrid, Lock, MapPin, Play, Quote,
    Shield, Star, Sun, TrendingUp, Users, Zap,
} from 'lucide-react';
import RegistrationWaitlistButton from '../registration-waitlist/RegistrationWaitlistButton';
import DashboardMockup, { CommunityFloat } from './DashboardMockup';

const solutionIcons = {
    gym: Dumbbell,
    yoga: Sun,
    'pt-studio': Users,
    cycling: Bike,
    wellness: HeartPulse,
    'fitness-studio': LayoutGrid,
    pilates: Activity,
    'boxing-studio': Zap,
    'martial-arts': Shield,
};

// Pill order follows the mockup; cards render in payload order.
const pillOrder = ['gym', 'yoga', 'pt-studio', 'cycling', 'wellness', 'fitness-studio', 'pilates', 'boxing-studio', 'martial-arts'];

const features = [
    { icon: Users, title: 'Member management', body: 'Keep all your member data in one place.' },
    { icon: CalendarCheck, title: 'Online bookings', body: 'Let members book classes, PT or appointments 24/7.' },
    { icon: CreditCard, title: 'Payments & billing', body: 'Automate payments and reduce admin.' },
    { icon: Lock, title: 'Access control', body: 'Integrate with door entry and manage access.' },
    { icon: TrendingUp, title: 'Reports & insights', body: 'Understand your business and make smarter decisions.' },
    { icon: MapPin, title: 'Multi-location', body: 'Manage one site or multiple locations.' },
];

const demoChecklist = [
    'Tailored to your business type',
    'See key features in action',
    'Ask questions with our team',
    'No pressure, no obligation',
];

const phoneClasses = [
    { icon: Zap, name: 'HIIT', time: 'Today 09:00' },
    { icon: Sun, name: 'Yoga', time: 'Today 10:00' },
    { icon: Activity, name: 'Pilates', time: 'Today 11:00' },
    { icon: Bike, name: 'Spin', time: 'Today 12:00' },
];

const testimonials = [
    {
        quote: 'gyms.software has completely transformed how we run our gym. It’s intuitive, powerful and our members love it.',
        name: 'James Carter', role: 'Owner, FitWorks Gym',
    },
    {
        quote: 'Booking, billing and access finally live in one place. Our front desk saves hours every single week.',
        name: 'Sofia Ramirez', role: 'Studio Director, Reform Pilates Co.',
    },
    {
        quote: 'We added a second location without adding admin. Multi-site reporting alone is worth the switch.',
        name: 'Daniel Okafor', role: 'Founder, Apex Martial Arts',
    },
];

const solutionAnchor = id => `solution-${id}`;

function SignupLink({ signup, className, children }) {
    if (!signup.open) {
        return <RegistrationWaitlistButton className={className}>{t(signup.closedMessage)}</RegistrationWaitlistButton>;
    }
    return <a className={className} href={signup.url}>{t(children)}</a>;
}

function Eyebrow({ children }) {
    return <span className="sp-eyebrow">{t(children)}</span>;
}

function Hero({ payload }) {
    return <section className="sp-hero sp-container" aria-labelledby="sp-hero-title">
        <div className="sp-hero-copy">
            <Eyebrow>{t("Solutions for every fitness business")}</Eyebrow>
            <h1 id="sp-hero-title">{t("Software solutions for")}<br /><span>{t("every fitness business.")}</span></h1>
            <p className="sp-lede">{t("Whether you run a gym, studio, PT business or multi-location brand, gyms.software gives you the tools to grow, manage and delight your members — all in one powerful platform.")}</p>
            <div className="sp-actions">
                <a className="sp-btn sp-btn-primary" href="#solutions">{t("Explore all solutions ")}<ArrowRight size={16} /></a>
                <a className="sp-btn sp-btn-secondary" href={payload.contactUrl}>{t("Book a demo")}</a>
            </div>
            <p className="sp-hero-note" aria-hidden="true">
                <span>{t("Find your solution")}<br />{t("below")}</span>
                <svg viewBox="0 0 90 70" fill="none" stroke="currentColor" strokeWidth="2.5" strokeLinecap="round" strokeLinejoin="round">
                    <path d="M8 8 C 40 10, 70 24, 66 54" />
                    <path d="M56 46 L 66 56 L 76 44" />
                </svg>
            </p>
        </div>
        <div className="sp-hero-visual">
            <DashboardMockup />
            <CommunityFloat />
        </div>
    </section>;
}

function SolutionPills({ solutions }) {
    const byId = Object.fromEntries(solutions.map(solution => [solution.id, solution]));

    return <nav className="sp-pills sp-container" aria-label={t("Jump to a solution")}>
        {t(pillOrder.filter(id => byId[id]).map(id => {
            const PillIcon = solutionIcons[id] ?? Dumbbell;
            return <a key={id} className="sp-pill" href={`#${solutionAnchor(id)}`}><PillIcon size={16} />{t(byId[id].title)}</a>;
        }))}
    </nav>;
}

function SolutionCard({ solution }) {
    const CardIcon = solutionIcons[solution.id] ?? Dumbbell;

    return <article className="sp-card" id={solutionAnchor(solution.id)}>
        <div className="sp-card-content">
            <span className="sp-icon-tile"><CardIcon size={20} /></span>
            <h3>{t(solution.title)}</h3>
            <p>{t(solution.tagline)}</p>
            <a className="sp-card-cta" href={solution.url}>{t("Explore ")}{t(solution.title)} <ArrowRight size={14} /></a>
        </div>
        <div className="sp-card-photo" role="img" aria-label={t(solution.imageAlt)} style={{ backgroundImage: `url('${solution.image}')` }} />
    </article>;
}

function SolutionsGrid({ solutions }) {
    return <section className="sp-section sp-container" id="solutions" aria-labelledby="sp-solutions-title">
        <header className="sp-section-head">
            <Eyebrow>{t("Our solutions")}</Eyebrow>
            <h2 id="sp-solutions-title">{t("Built for ")}<span>{t("your business.")}</span></h2>
            <p>{t("Explore our tailored solutions for fitness businesses of every type and size.")}</p>
        </header>
        <div className="sp-grid">{solutions.map(solution => <SolutionCard key={solution.id} solution={solution} />)}</div>
    </section>;
}

function FeatureStrip() {
    return <section className="sp-section sp-container" aria-labelledby="sp-features-title">
        <header className="sp-section-head">
            <Eyebrow>{t("Why gyms.software")}</Eyebrow>
            <h2 id="sp-features-title">{t("More than booking ")}<span>{t("software.")}</span></h2>
            <p>{t("Powerful features to help you run, grow and streamline your business, whatever your fitness focus.")}</p>
        </header>
        <div className="sp-features">
            {features.map(({ icon: FeatureIcon, title, body }) => <div className="sp-feature" key={title}>
                <span className="sp-icon-tile sp-icon-tile-lg"><FeatureIcon size={20} /></span>
                <h3>{t(title)}</h3>
                <p>{t(body)}</p>
            </div>)}
        </div>
    </section>;
}

function BookingPhone() {
    return <div className="sp-phone" aria-hidden="true">
        <div className="sp-phone-notch" />
        <p className="sp-phone-title">{t("Book a Class")}</p>
        <ul>
            {phoneClasses.map(({ icon: ClassIcon, name, time }) => <li key={name}>
                <span className="sp-phone-avatar"><ClassIcon size={13} /></span>
                <div><strong>{t(name)}</strong><em>{t(time)}</em></div>
            </li>)}
        </ul>
        <span className="sp-phone-cta">{t("Book Now")}</span>
    </div>;
}

function DemoSection({ payload }) {
    return <section className="sp-section sp-container" aria-labelledby="sp-demo-title">
        <div className="sp-demo">
            <div className="sp-demo-copy">
                <Eyebrow>{t("See it in action")}</Eyebrow>
                <h2 id="sp-demo-title">{t("A platform that fits ")}<span>{t("your world.")}</span></h2>
                <p>{t("Take a live walkthrough of gyms.software and see how it can work for your business.")}</p>
                <ul className="sp-demo-list">
                    {demoChecklist.map(item => <li key={item}><span className="sp-check"><Check size={12} strokeWidth={3.2} /></span>{t(item)}</li>)}
                </ul>
                <div className="sp-actions">
                    <a className="sp-btn sp-btn-primary" href={payload.contactUrl}>{t("Book a live demo ")}<ArrowRight size={16} /></a>
                    <SignupLink signup={payload.signup} className="sp-btn sp-btn-secondary">{t("Start 14-day trial")}</SignupLink>
                </div>
            </div>
            <div className="sp-demo-visual" aria-hidden="true">
                <DashboardMockup compact />
                <BookingPhone />
                <span className="sp-watch"><span className="sp-watch-play"><Play size={13} fill="currentColor" /></span>{t("Watch 2 min")}<br />{t("Overview")}</span>
            </div>
        </div>
    </section>;
}

function Testimonials() {
    const [index, setIndex] = useState(0);
    const count = testimonials.length;
    const active = testimonials[index];
    const initials = active.name.split(' ').map(part => part[0]).join('');

    return <section className="sp-section sp-container sp-testimonial-section" aria-labelledby="sp-testimonials-title">
        <div className="sp-testimonial-copy">
            <Eyebrow>{t("Trusted by fitness businesses")}</Eyebrow>
            <h2 id="sp-testimonials-title">{t("Real businesses. ")}<span>{t("Real results.")}</span></h2>
            <p>{t("Join thousands of gym owners, studio operators and fitness professionals using gyms.software to build stronger businesses.")}</p>
        </div>
        <figure className="sp-quote">
            <Quote className="sp-quote-mark" size={26} aria-hidden="true" />
            <blockquote>{t(active.quote)}</blockquote>
            <figcaption>
                <span className="sp-quote-avatar" aria-hidden="true">{t(initials)}</span>
                <span className="sp-quote-who"><strong>{t(active.name)}</strong><em>{t(active.role)}</em></span>
                <span className="sp-quote-stars" aria-label={t("Rated 5 out of 5")}>
                    {t(Array.from({ length: 5 }, (_, star) => <Star key={star} size={15} fill="currentColor" strokeWidth={0} />))}
                </span>
            </figcaption>
            <div className="sp-quote-nav">
                <button type="button" onClick={() => setIndex((index - 1 + count) % count)} aria-label={t("Previous testimonial")}><ChevronLeft size={16} /></button>
                <button type="button" onClick={() => setIndex((index + 1) % count)} aria-label={t("Next testimonial")}><ChevronRight size={16} /></button>
            </div>
            <span className="sr-only" role="status">{t("Testimonial ")}{t(index + 1)}{t(" of ")}{t(count)}</span>
        </figure>
    </section>;
}

function FinalCta() {
    return <section className="sp-section sp-container" aria-labelledby="sp-final-title">
        <div className="sp-final">
            <h2 id="sp-final-title">{t("Ready to find your perfect solution?")}</h2>
            <p>{t("Join thousands of fitness businesses already growing with gyms.software.")}</p>
            <a className="sp-btn sp-btn-primary" href="#solutions">{t("Explore all solutions ")}<ArrowRight size={16} /></a>
        </div>
    </section>;
}

export default function SolutionsPage({ payload }) {
    return <div className="sp-page">
        <Hero payload={payload} />
        <SolutionPills solutions={payload.solutions} />
        <SolutionsGrid solutions={payload.solutions} />
        <FeatureStrip />
        <DemoSection payload={payload} />
        <Testimonials />
        <FinalCta />
    </div>;
}
