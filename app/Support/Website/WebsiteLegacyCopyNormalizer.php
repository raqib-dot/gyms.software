<?php

namespace App\Support\Website;

final class WebsiteLegacyCopyNormalizer
{
    /**
     * @param  array<string|int, mixed>  $content
     * @return array<string|int, mixed>
     */
    public function normalize(array $content): array
    {
        $normalized = [];

        foreach ($content as $key => $value) {
            if (! is_string($key) && ! is_int($key)) {
                continue;
            }

            $normalized[$key] = $this->normalizeValue($value);
        }

        return $normalized;
    }

    private function normalizeValue(mixed $value): mixed
    {
        if (is_array($value)) {
            $normalized = [];

            foreach ($value as $nestedKey => $nestedValue) {
                if (! is_string($nestedKey) && ! is_int($nestedKey)) {
                    continue;
                }

                $normalized[$nestedKey] = $this->normalizeValue($nestedValue);
            }

            return $normalized;
        }

        if (! is_scalar($value)) {
            return $value;
        }

        $stringValue = (string) $value;

        if ($stringValue === '') {
            return $stringValue;
        }

        return $this->replacements()[$this->canonicalize($stringValue)] ?? $stringValue;
    }

    /**
     * @return array<string, string>
     */
    private function replacements(): array
    {
        static $indexed = null;

        if (is_array($indexed)) {
            return $indexed;
        }

        $replacements = [
            'KEY ENVIRONMENT' => 'Training Environment',
            'A harder consumer brand for members who train with intent.' => 'A performance-focused gym experience for members who train with purpose.',
            'Strength operators need more than a plain schedule and a pricing table. This composition leads with progress, programming, and access.' => 'Built for serious training with clear programming, expert coaching, and measurable progress.',
            'Show your classes, memberships, coaching standards, timetable, and first-visit details with bold training imagery and clear calls to action.' => 'Built for people who actually want results: coached strength, hard conditioning, and a training floor that keeps you consistent.',
            'Build strength. Improve conditioning. Start with confidence.' => 'Built for people who actually want results: coached strength, hard conditioning, and a training floor that keeps you consistent.',
            'Coached strength, conditioning, and memberships made easy, so you can pick a plan, book a session, and start training with confidence.' => 'Built for people who actually want results: coached strength, hard conditioning, and a training floor that keeps you consistent.',
            'Strength training, conditioning, and memberships built for real progress.' => 'Built for people who actually want results: coached strength, hard conditioning, and a training floor that keeps you consistent.',
            'Premium strength memberships, day passes, and coaching built for real progress.' => 'Built for people who actually want results: coached strength, hard conditioning, and a training floor that keeps you consistent.',
            'Clear coaching. Real progress. Easy next steps.' => 'Start strong. Train hard. Keep coming back.',
            'Coached strength and conditioning built around clear programming, structured sessions, and access levels that make joining straightforward.' => 'Coached strength and conditioning with clear sessions, smart progressions, and options that make it easy to begin.',
            'Every published plan gives members a clear route to join.' => 'Choose the plan that fits your week, from drop-ins to full training access.',
            'Classes stay synced from your live timetable.' => 'Find coached strength and conditioning sessions as soon as the timetable is live.',
            'Clear standards, coach support, and a focused floor make the gym easier to join and easier to stick with.' => 'A focused floor, supportive coaches, and members who take training seriously.',
            'Structured training led by experienced coaches.' => 'Clear sessions, direct coaching, and simple next steps so training stops feeling random and starts becoming routine.',
            'Every session has a clear plan, simple coaching cues, and progressions that help you train with confidence from the first warm-up.' => 'Clear sessions, direct coaching, and simple next steps so training stops feeling random and starts becoming routine.',
            'Build muscle, fitness, and confidence.' => 'Build strength, conditioning, and confidence with work that has purpose every time you step onto the floor.',
            'Build real strength, sharper fitness, and better movement with training that balances heavy lifts, conditioning, and recovery.' => 'Build strength, conditioning, and confidence with work that has purpose every time you step onto the floor.',
            'Train in a focused, welcoming environment.' => 'Train around people who take effort seriously, respect the process, and help you keep showing up.',
            'Train on a focused floor with coaches and members who keep standards high, welcome questions, and help you stay consistent.' => 'Train around people who take effort seriously, respect the process, and help you keep showing up.',
            'A training week members can understand at a glance.' => 'Find the session that fits your goal.',
            'Add classes to show upcoming strength and conditioning sessions here.' => 'New sessions are being added soon. Contact the team to ask what is running this week.',
            'Access levels for every level of commitment.' => 'Choose your membership.',
            'Help new members plan their first visit.' => 'Your first session starts here.',
            'Your timetable shows members the essentials: time, session, location, duration, and what to expect.' => 'Pick your next session and know exactly what you are walking into.',
            'Straightforward plans for serious training.' => 'Simple options. Serious training.',
            'Everything new members need before they arrive.' => 'Ready to train? Here is how to find us.',
            'Plan your first session.' => 'Plan your first visit.',
            'Keep the front door focused on what ambitious members want to know first.' => 'See classes, memberships, and next steps quickly from the first screen.',
            'Membership preview' => 'Membership Preview',
            'Memberships should feel like access to a compound, not a commodity.' => 'Memberships are designed as premium access to coaching, community, and results.',
            'Every website-visible plan appears here so prospects can compare options without leaving the homepage.' => 'Compare every plan in one place and choose the fit for your goals.',
            'Use this template when the gym needs to read like a serious training environment from the first screen.' => 'Built for gyms that want a confident, high-performance first impression.',
            'Use the contact page like a final pre-visit briefing: where to go, when to arrive, and how to start training.' => 'Contact details, opening hours, and first-visit guidance are all in one place.',
            'The feature image gives the memberships page a stronger premium cue before the member compares plans.' => 'The featured image highlights the experience behind each membership.',
            'Why it works' => 'Why It Works',
            'Our featured plan is a strong starting point, with every option clearly laid out.' => 'Start with our most popular plan, then compare every option clearly.',
            'The schedule sits inside a calmer, hospitality-led wrapper, but the interaction stays fast.' => 'The schedule is calm, clear, and fast to browse on any device.',
            'Handle the final step like a concierge desk: calm, direct, and clearly premium.' => 'The final step is simple: contact the team and plan your visit with confidence.',
            'A softer public site for studios built around practice and ritual.' => 'A calmer website style for studios focused on practice and routine.',
            'Gentle language and clear guidance help you settle in and book with confidence.' => 'Clear, supportive language helps members settle in and book confidently.',
            'Member promise' => 'Member Promise',
            'Let the homepage feel like the first minute inside the studio: calm, clear, and intentional.' => 'The homepage welcomes members with a calm, clear, and intentional tone.',
            'Class schedule' => 'Class Schedule',
            'A schedule board that feels calm without becoming vague.' => 'A clear schedule board that stays calm and easy to scan.',
            'The mobile rail stays thumb-friendly, and the desktop board stays crisp enough for regular students planning the week.' => 'Mobile and desktop layouts both keep class planning fast and clear.',
            'See the calm studio environment behind every membership.' => 'See the studio environment behind every membership tier.',
            'Programming preview' => 'Programming Highlights',
            'Show the next blocks before the member hits the schedule page.' => 'See upcoming sessions before opening the full timetable.',
            'Keep plans clear, but frame them through coaching access and training rhythm.' => 'Compare plans by coaching support, class access, and training frequency.',
            'Pick the plan that gives you coaching, accountability, and consistency.' => 'Pick the plan that keeps you coached, accountable, and consistent.',
            'The schedule becomes horizontal and thumb-friendly on mobile, then compresses into a cleaner desktop grid.' => 'Browse the timetable easily on mobile and desktop.',
            'Clear class names, times, and locations make booking simple.' => 'Clear class names, times, and locations make booking fast.',
            'Pair the denser timetable with a second visual that reinforces team training and coaching tempo.' => 'A supporting image brings the team atmosphere to life beside the timetable.',
            'Live disciplines' => 'Live classes',
            'Lead with classes that look like a card, not a brochure.' => 'Boxing, kickboxing, and conditioning classes running all week.',
            'Train by discipline with clear paths from fundamentals to fight prep.' => 'From fundamentals to fight prep, every class has a clear path forward.',
            'Sharper structure and cleaner hierarchy keep the combat homepage focused on live disciplines and real training energy.' => 'Train with structured coaching, live classes, and real fight-camp energy.',
            'Frame plans like passes into the camp.' => 'Membership plans built for serious training.',
            'Give the lead offer the energy of the main event and keep the rest of the line-up visible.' => 'Start with our featured plan, then compare every option at a glance.',
            'The public site should land with the same confidence as a well-shot fight poster.' => 'Get a feel for the coaching floor and fight-ready atmosphere before your first visit.',
            'The class page reads like an active fight card: fast, direct, and built around the next session.' => 'Find today\'s classes fast and choose the right session for your level.',
            'Give the classes page a second visual hit so the timetable feels like an active fight card.' => 'See the pace and energy of the gym before you step onto the floor.',
            'Combat gyms convert better when plans are framed by what training unlocks, not just by billing language.' => 'Each membership tier is built around coaching access, class frequency, and long-term progress.',
            'A composed member-facing front door for premium clubs and recovery-led spaces.' => 'A calm, premium space for training, recovery, and wellbeing.',
            'A softer rhythm without losing conversion clarity' => 'A peaceful atmosphere that still keeps goals on track',
            'Publish guided sessions without losing the quieter pace.' => 'Explore upcoming classes and recovery sessions in seconds.',
            'A lighter visual rhythm for classes and guided sessions.' => 'A clear weekly timetable for classes, recovery, and reset.',
            'Keep the mobile rail fast and the desktop board crisp without losing the quieter brand tone.' => 'Browse quickly on mobile or desktop and choose the right session for your day.',
            'Let the timetable feel helpful rather than noisy.' => 'Simple, clear scheduling for a calmer routine.',
            'Sell recovery, access, and atmosphere as much as equipment.' => 'Choose the plan that supports training, recovery, and everyday wellbeing.',
            'Premium wellness gyms need the membership page to feel aspirational, not transactional.' => 'Each tier combines coaching access, class options, and recovery benefits.',
            'Keep the last step curated and premium, but still practical.' => 'Contact the team, find the club, and plan your arrival in minutes.',
        ];

        $indexed = [];

        foreach ($replacements as $legacy => $replacement) {
            $indexed[$this->canonicalize($legacy)] = $replacement;
        }

        return $indexed;
    }

    private function canonicalize(string $value): string
    {
        $normalized = preg_replace('/\s+/u', ' ', trim($value));

        if (! is_string($normalized)) {
            $normalized = trim($value);
        }

        return strtolower($normalized);
    }
}
