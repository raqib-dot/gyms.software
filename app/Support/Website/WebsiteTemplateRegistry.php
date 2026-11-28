<?php

namespace App\Support\Website;

final class WebsiteTemplateRegistry
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        return [
            $this->template(
                key: 'strength',
                name: __('website.templates.strength.name'),
                identity: 'strength-plate',
                heroImagePath: '/images/website-templates/strength-hero.jpg',
                previewImagePath: '/images/website-templates/strength-preview.jpg',
                palette: ['primary' => '#d6ff3f', 'secondary' => '#ffffff', 'surface' => '#000000', 'ink' => '#ffffff'],
                eyebrow: __('website.templates.strength.eyebrow'),
                headline: __('website.templates.strength.headline'),
                supporting: __('website.templates.strength.supporting'),
                highlights: [
                    __('website.templates.strength.highlights.strength_coaching'),
                    __('website.templates.strength.highlights.progress_tracking'),
                    __('website.templates.strength.highlights.athlete_community'),
                ],
                galleryTags: [
                    __('website.templates.strength.gallery_tags.power'),
                    __('website.templates.strength.gallery_tags.performance'),
                    __('website.templates.strength.gallery_tags.coaching'),
                ]
            ),
            $this->template(
                key: 'boutique',
                name: __('website.templates.boutique.name'),
                identity: 'boutique-editorial',
                heroImagePath: '/images/website-templates/boutique-hero.jpg',
                previewImagePath: '/images/website-templates/boutique-preview.jpg',
                palette: ['primary' => '#0064E0', 'secondary' => '#47A5FA', 'surface' => '#FFFFFF', 'ink' => '#1C2B33'],
                eyebrow: __('website.templates.boutique.eyebrow'),
                headline: __('website.templates.boutique.headline'),
                supporting: __('website.templates.boutique.supporting'),
                highlights: [
                    __('website.templates.boutique.highlights.small_group_classes'),
                    __('website.templates.boutique.highlights.personal_coaching'),
                    __('website.templates.boutique.highlights.premium_studio'),
                ],
                galleryTags: [
                    __('website.templates.boutique.gallery_tags.studio'),
                    __('website.templates.boutique.gallery_tags.classes'),
                    __('website.templates.boutique.gallery_tags.premium'),
                ]
            ),
            $this->template(
                key: 'yoga',
                name: __('website.templates.yoga.name'),
                identity: 'yoga-breath',
                heroImagePath: '/images/website-templates/yoga-hero.jpg',
                previewImagePath: '/images/website-templates/yoga-preview.jpg',
                palette: ['primary' => '#14b8a6', 'secondary' => '#84cc16', 'surface' => '#081412', 'ink' => '#f0fdfa'],
                eyebrow: __('website.templates.yoga.eyebrow'),
                headline: __('website.templates.yoga.headline'),
                supporting: __('website.templates.yoga.supporting'),
                highlights: [
                    __('website.templates.yoga.highlights.mindful_movement'),
                    __('website.templates.yoga.highlights.expert_instructors'),
                    __('website.templates.yoga.highlights.calm_community'),
                ],
                galleryTags: [
                    __('website.templates.yoga.gallery_tags.mindful'),
                    __('website.templates.yoga.gallery_tags.balance'),
                    __('website.templates.yoga.gallery_tags.calm'),
                ]
            ),
            $this->template(
                key: 'functional',
                name: __('website.templates.functional.name'),
                identity: 'functional-grid',
                heroImagePath: '/images/website-templates/functional-hero.jpg',
                previewImagePath: '/images/website-templates/functional-preview.jpg',
                palette: ['primary' => '#22c55e', 'secondary' => '#06b6d4', 'surface' => '#071316', 'ink' => '#ecfeff'],
                eyebrow: __('website.templates.functional.eyebrow'),
                headline: __('website.templates.functional.headline'),
                supporting: __('website.templates.functional.supporting'),
                highlights: [
                    __('website.templates.functional.highlights.coach_led_sessions'),
                    __('website.templates.functional.highlights.team_energy'),
                    __('website.templates.functional.highlights.results_focused'),
                ],
                galleryTags: [
                    __('website.templates.functional.gallery_tags.community'),
                    __('website.templates.functional.gallery_tags.performance'),
                    __('website.templates.functional.gallery_tags.coaching'),
                ]
            ),
            $this->template(
                key: 'combat',
                name: __('website.templates.combat.name'),
                identity: 'combat-canvas',
                heroImagePath: '/images/website-templates/combat-hero.jpg',
                previewImagePath: '/images/website-templates/combat-preview.jpg',
                palette: ['primary' => '#ef4444', 'secondary' => '#f59e0b', 'surface' => '#14090a', 'ink' => '#fff7ed'],
                eyebrow: __('website.templates.combat.eyebrow'),
                headline: __('website.templates.combat.headline'),
                supporting: __('website.templates.combat.supporting'),
                highlights: [
                    __('website.templates.combat.highlights.fight_skills'),
                    __('website.templates.combat.highlights.conditioning'),
                    __('website.templates.combat.highlights.all_levels'),
                ],
                galleryTags: [
                    __('website.templates.combat.gallery_tags.fighting'),
                    __('website.templates.combat.gallery_tags.conditioning'),
                    __('website.templates.combat.gallery_tags.intensity'),
                ]
            ),
            $this->template(
                key: 'wellness',
                name: __('website.templates.wellness.name'),
                identity: 'wellness-reserve',
                heroImagePath: '/images/website-templates/wellness-hero.jpg',
                previewImagePath: '/images/website-templates/wellness-preview.jpg',
                palette: ['primary' => '#d4a373', 'secondary' => '#2a9d8f', 'surface' => '#0d1320', 'ink' => '#f8fafc'],
                eyebrow: __('website.templates.wellness.eyebrow'),
                headline: __('website.templates.wellness.headline'),
                supporting: __('website.templates.wellness.supporting'),
                highlights: [
                    __('website.templates.wellness.highlights.recovery_focus'),
                    __('website.templates.wellness.highlights.premium_environment'),
                    __('website.templates.wellness.highlights.holistic_coaching'),
                ],
                galleryTags: [
                    __('website.templates.wellness.gallery_tags.recovery'),
                    __('website.templates.wellness.gallery_tags.wellbeing'),
                    __('website.templates.wellness.gallery_tags.premium'),
                ]
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function resolve(?string $key): array
    {
        return $this->find($key) ?? $this->default();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(?string $key): ?array
    {
        foreach ($this->all() as $template) {
            if ($template['key'] === $key) {
                return $template;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function default(): array
    {
        return $this->all()[0];
    }

    /**
     * @param  array<int, string>  $galleryTags
     * @param  array<string, string>  $palette
     * @param  array<int, string>  $highlights
     * @return array<string, mixed>
     */
    private function template(
        string $key,
        string $name,
        string $identity,
        string $heroImagePath,
        string $previewImagePath,
        array $palette,
        string $eyebrow,
        string $headline,
        string $supporting,
        array $highlights,
        array $galleryTags,
    ): array {
        $supportedPages = ['home', 'classes', 'memberships', 'contact'];
        $views = [
            'home' => "tenant.templates.{$key}.home",
            'classes' => "tenant.templates.{$key}.classes",
            'memberships' => "tenant.templates.{$key}.memberships",
            'contact' => "tenant.templates.{$key}.contact",
        ];

        if ($key === 'strength') {
            $supportedPages = ['home', 'facilities', 'classes', 'memberships', 'contact'];
            $views['facilities'] = 'tenant.templates.strength.facilities';
        }

        if ($key === 'boutique') {
            $supportedPages = ['home', 'facilities', 'memberships', 'classes', 'contact'];
            $views['classes'] = 'tenant.templates.boutique.classes';
            $views['facilities'] = 'tenant.templates.boutique.facilities';
        }

        return [
            'key' => $key,
            'name' => $name,
            'identity' => $identity,
            'hero_image_path' => $heroImagePath,
            'preview_image_path' => $previewImagePath,
            'supported_pages' => $supportedPages,
            'views' => $views,
            'palette' => $palette,
            'eyebrow' => $eyebrow,
            'headline' => $headline,
            'supporting' => $supporting,
            'highlights' => $highlights,
            'gallery_tags' => $galleryTags,
            'copy_defaults' => $this->copyDefaults($key, $name, $eyebrow, $headline, $supporting, $highlights),
        ];
    }

    /**
     * @param  array<int, string>  $highlights
     * @return array<string, mixed>
     */
    private function copyDefaults(
        string $key,
        string $name,
        string $eyebrow,
        string $headline,
        string $supporting,
        array $highlights,
    ): array {
        $common = [
            'site' => [
                'nav' => [
                    'label' => $name.' website',
                ],
                'footer' => [
                    'tagline' => 'Stronger every day.',
                ],
            ],
            'home' => [
                'hero' => [
                    'eyebrow' => $eyebrow,
                    'chips' => $highlights,
                ],
                'callout' => [
                    'eyebrow' => 'Why Members Stay',
                ],
            ],
            'classes' => [
                'hero' => [
                    'eyebrow' => $eyebrow,
                ],
                'editorial' => [
                    'title' => $headline,
                    'copy' => $supporting,
                ],
            ],
            'memberships' => [
                'hero' => [
                    'eyebrow' => 'Membership options',
                ],
            ],
            'contact' => [
                'hero' => [
                    'chips' => [],
                ],
                'hours' => [
                    'eyebrow' => 'Opening hours',
                    'empty_state' => 'Opening hours will appear here soon.',
                ],
            ],
        ];

        $overrides = match ($key) {
            'strength' => [
                'home' => [
                    'hero' => [
                        'badge' => 'Train smarter · Live stronger',
                        'note' => 'No shortcuts, no guesswork: hard training, clear coaching, and day-pass entry points for people who want results.',
                        'cta_label' => 'Start Your Journey',
                        'secondary_cta_label' => 'View Programs',
                        'chips' => ['Hard training', 'Day pass access', 'Coach-led consistency'],
                        'features' => [
                            [
                                'title' => 'Expert Coaches',
                                'copy' => 'Qualified & experienced',
                                'icon' => 'people',
                            ],
                            [
                                'title' => 'Tailored Programs',
                                'copy' => 'Built for your goals',
                                'icon' => 'target',
                            ],
                            [
                                'title' => 'Supportive Community',
                                'copy' => 'Train together. Grow together.',
                                'icon' => 'community',
                            ],
                        ],
                        'pillars' => [
                            [
                                'title' => 'Discipline',
                                'copy' => 'Stay focused',
                                'icon' => 'discipline',
                            ],
                            [
                                'title' => 'Focus',
                                'copy' => 'Block out distractions',
                                'icon' => 'target',
                            ],
                            [
                                'title' => 'Consistency',
                                'copy' => 'Show up daily',
                                'icon' => 'people',
                            ],
                            [
                                'title' => 'Success',
                                'copy' => 'Be unstoppable',
                                'icon' => 'trophy',
                            ],
                        ],
                    ],
                    'values' => [
                        [
                            'title' => 'Results Focused',
                            'copy' => 'We focus on real progress and lasting results.',
                            'icon' => 'trophy',
                        ],
                        [
                            'title' => 'Stronger Together',
                            'copy' => 'A community that motivates and supports you.',
                            'icon' => 'strength',
                        ],
                        [
                            'title' => 'Flexible Access',
                            'copy' => 'Train with your schedule with flexible options.',
                            'icon' => 'calendar',
                        ],
                        [
                            'title' => 'Wellness Driven',
                            'copy' => 'It is more than physical. We care about you.',
                            'icon' => 'heart',
                        ],
                    ],
                    'programs' => [
                        'eyebrow' => 'Programs for you',
                        'heading' => 'Find the session that fits your',
                        'heading_accent' => 'goal.',
                        'copy' => 'Whether you are here to build strength, improve fitness or boost confidence, we will help you get there.',
                        'cta_label' => 'Explore Programs',
                    ],
                    'story' => [
                        'eyebrow' => 'Training that works',
                        'metrics' => [
                            [
                                'label' => 'Coaching',
                                'copy' => 'Know what to do, how to move, and where to push every time you train.',
                            ],
                            [
                                'label' => 'Conditioning',
                                'copy' => 'Build your engine with sessions that mix pace, effort, and purpose.',
                            ],
                            [
                                'label' => 'Culture',
                                'copy' => 'A focused floor, supportive coaches, and members who take training seriously.',
                            ],
                        ],
                    ],
                    'why' => [
                        'eyebrow' => 'Why train with us?',
                        'cards' => [
                            [
                                'title' => 'Coaching That Keeps You Consistent',
                                'copy' => 'Clear sessions, direct coaching, and simple next steps so training stops feeling random and starts becoming routine.',
                            ],
                            [
                                'title' => 'Strength Work Built Around Progress',
                                'copy' => 'Build strength, conditioning, and confidence with work that has purpose every time you step onto the floor.',
                            ],
                            [
                                'title' => 'A Floor With Standards',
                                'copy' => 'Train around people who take effort seriously, respect the process, and help you keep showing up.',
                            ],
                        ],
                    ],
                    'classes' => [
                        'eyebrow' => 'Featured sessions',
                        'empty_state' => 'New sessions are being added soon. Contact the team to ask what’s running this week.',
                    ],
                    'memberships' => [
                        'eyebrow' => 'Membership',
                        'heading' => 'Worth Every Rep',
                        'empty_state' => 'Memberships are being finalised. Contact the team and we will help you start.',
                    ],
                    'callout' => [
                        'eyebrow' => 'First visit',
                        'cta_label' => 'Get Directions',
                    ],
                    'cta' => [
                        'heading' => 'Ready to Transform?',
                        'heading_accent' => 'Start Today.',
                        'cta_label' => 'Start My Journey',
                        'items' => [
                            [
                                'title' => 'Join Now',
                                'copy' => 'It is quick & easy',
                                'icon' => 'bolt',
                            ],
                            [
                                'title' => 'All Levels',
                                'copy' => 'Beginners welcome',
                                'icon' => 'people',
                            ],
                            [
                                'title' => 'No Excuses',
                                'copy' => 'Just results',
                                'icon' => 'target',
                            ],
                        ],
                    ],
                    // Consumed by the memberships page; the homepage does not
                    // show reviews, having no real member-review source.
                    'testimonials' => [
                        [
                            'quote' => 'Best progress I have made in years.',
                            'name' => 'Member review',
                        ],
                        [
                            'quote' => 'I finally stayed consistent because the sessions made sense every week.',
                            'name' => 'Member review',
                        ],
                        [
                            'quote' => 'The coaching helped me train harder without guessing what to do next.',
                            'name' => 'Member review',
                        ],
                    ],
                ],
                'classes' => [
                    'hero' => [
                        'badge' => 'Training timetable',
                        'eyebrow' => 'Training timetable',
                        'cta_label' => 'View memberships',
                        'note' => 'Pick a session, see the focus, and arrive ready to train.',
                        'chips' => ['Strength blocks', 'Conditioning work', 'Coach-led'],
                    ],
                    'editorial' => [
                        'eyebrow' => 'Session focus',
                        'highlights' => [
                            [
                                'title' => 'Lift with confidence',
                                'copy' => 'Build strength with coached technique, smart progressions, and support at every level.',
                            ],
                            [
                                'title' => 'Condition with purpose',
                                'copy' => 'Improve fitness with sessions that show you what to push and why.',
                            ],
                            [
                                'title' => 'Keep momentum',
                                'copy' => 'Find your next session quickly so training becomes part of your week.',
                            ],
                        ],
                    ],
                ],
                'memberships' => [
                    'hero' => [
                        'badge' => 'Premium membership access',
                        'eyebrow' => 'Memberships',
                        'cta_label' => 'Start With Day Pass',
                        'note' => 'Flexible memberships built around real progress, clear pricing, and a low-friction day pass.',
                        'chips' => ['Day pass offer', 'Clear plan grid', 'Most popular highlight'],
                    ],
                    'editorial' => [
                        'highlights' => [
                            [
                                'title' => 'Flexible Memberships',
                                'copy' => 'Compare every plan in a clean grid with clear billing, short benefits, and confident next steps.',
                            ],
                            [
                                'title' => 'Day Pass First',
                                'copy' => 'Give new members a low-commitment way to feel the floor before choosing a membership.',
                            ],
                            [
                                'title' => 'Premium Conversion Flow',
                                'copy' => 'Use lime CTAs, trust signals, reviews, and a final day-pass prompt to drive action.',
                            ],
                        ],
                    ],
                ],
                'contact' => [
                    'hero' => [
                        'badge' => 'Visit the floor',
                        'eyebrow' => 'Start training',
                        'cta_label' => 'Speak to the team',
                        'chips' => ['Get directions', 'Ask a question', 'Plan your visit'],
                    ],
                ],
            ],
            'boutique' => [
                'home' => [
                    'hero' => [
                        'badge' => 'Studio store',
                        'note' => 'A bright, product-led studio experience with simple choices and cinematic imagery.',
                        'chips' => ['Gallery-style studio', 'Blue pill CTAs', 'Clean class discovery'],
                    ],
                    'story' => [
                        'eyebrow' => 'Gallery-style studio experience',
                        'points' => [
                            'Photography-first sections that make the studio feel desirable',
                            'Clear class and membership cards with calm retail spacing',
                            'Alternating light and dark moments that keep the page moving',
                        ],
                    ],
                    'classes' => [
                        'eyebrow' => 'Class products',
                        'empty_state' => 'Fresh classes are on the way. Check back soon.',
                    ],
                    'memberships' => [
                        'eyebrow' => 'Access cards',
                        'empty_state' => 'Membership options will be available shortly.',
                    ],
                    'callout' => [
                        'eyebrow' => 'Immersive moment',
                        'title' => 'Make the studio easy to choose.',
                    ],
                ],
                'classes' => [
                    'hero' => [
                        'badge' => 'Class gallery',
                        'eyebrow' => 'Boutique classes',
                        'cta_label' => 'View the timetable',
                        'chips' => ['Signature sessions', 'Simple booking cues', 'Studio energy'],
                    ],
                ],
                'memberships' => [
                    'hero' => [
                        'badge' => 'Access gallery',
                        'eyebrow' => 'Membership options',
                        'cta_label' => 'Explore memberships',
                        'chips' => ['Flexible access', 'Featured plan', 'Clear pricing'],
                    ],
                ],
                'contact' => [
                    'hero' => [
                        'badge' => 'Studio support',
                        'eyebrow' => 'Visit the studio',
                        'cta_label' => 'Contact the team',
                        'chips' => ['Membership help', 'Visit details', 'Quick answers'],
                    ],
                ],
            ],
            'yoga' => [
                'home' => [
                    'hero' => [
                        'badge' => 'Mindful movement',
                        'eyebrow' => 'Yoga and Pilates studio',
                        'note' => 'A calm and welcoming space to build strength, flexibility, and balance.',
                        'chips' => ['Practice-led', 'All levels welcome', 'Supportive community'],
                    ],
                    'story' => [
                        'eyebrow' => 'Studio philosophy',
                        'points' => [
                            'Guided classes for strength, mobility, and calm',
                            'Friendly instructors who meet members where they are',
                            'Memberships designed to support long-term practice',
                        ],
                    ],
                    'classes' => [
                        'eyebrow' => 'Classes preview',
                        'empty_state' => 'New class times will be posted soon.',
                    ],
                    'memberships' => [
                        'eyebrow' => 'Membership options',
                    ],
                ],
                'classes' => [
                    'hero' => [
                        'badge' => 'Practice schedule',
                        'eyebrow' => 'Yoga classes',
                        'cta_label' => 'See the board',
                        'note' => 'Find classes that match the right pace and intention for each member.',
                        'chips' => ['Flows', 'Breath-led', 'Guided practice'],
                    ],
                ],
                'memberships' => [
                    'hero' => [
                        'badge' => 'Practice memberships',
                        'cta_label' => 'Explore memberships',
                        'note' => 'Choose a plan that supports consistency, wellbeing, and mindful progress.',
                        'chips' => ['Recommended plan', 'Flexible options', 'Practice support'],
                    ],
                ],
                'contact' => [
                    'hero' => [
                        'badge' => 'Studio contact',
                        'eyebrow' => 'Visit the studio',
                        'cta_label' => 'Call us',
                        'note' => 'Reach out for class guidance, membership help, or first-visit support.',
                        'chips' => ['Find the studio', 'Ask a question', 'Plan your first class'],
                    ],
                ],
            ],
            'functional' => [
                'home' => [
                    'hero' => [
                        'badge' => 'Performance training',
                        'eyebrow' => 'Functional fitness',
                        'note' => 'High-energy coaching that builds strength, stamina, and confidence.',
                        'chips' => ['Coach-led workouts', 'Team motivation', 'Measured progress'],
                    ],
                    'story' => [
                        'eyebrow' => 'Performance metrics',
                        'metrics' => [
                            [
                                'label' => 'Weekly classes',
                                'copy' => 'A packed timetable keeps training consistent and engaging.',
                            ],
                            [
                                'label' => 'Active members',
                                'copy' => 'Train with a driven community that keeps motivation high.',
                            ],
                            [
                                'label' => 'Coaching team',
                                'copy' => 'Certified coaches help members move better and train smarter.',
                            ],
                        ],
                    ],
                    'classes' => [
                        'eyebrow' => 'Upcoming classes',
                        'empty_state' => 'Class times are on the way. Check back soon.',
                    ],
                    'memberships' => [
                        'eyebrow' => 'Membership options',
                    ],
                ],
                'classes' => [
                    'hero' => [
                        'badge' => 'Training timetable',
                        'eyebrow' => 'Functional timetable',
                        'cta_label' => 'See schedule',
                        'chips' => ['Team workouts', 'Strength and conditioning', 'Coach support'],
                    ],
                ],
                'memberships' => [
                    'hero' => [
                        'badge' => 'Training memberships',
                        'cta_label' => 'Compare memberships',
                        'chips' => ['Flexible plans', 'Featured option', 'Community perks'],
                    ],
                ],
                'contact' => [
                    'hero' => [
                        'badge' => 'Talk to the team',
                        'eyebrow' => 'Visit the gym',
                        'cta_label' => 'Call us',
                        'chips' => ['Meet a coach', 'Book a visit', 'Get started'],
                    ],
                ],
            ],
            'combat' => [
                'home' => [
                    'hero' => [
                        'badge' => 'Fight training',
                        'eyebrow' => 'Combat training',
                        'note' => 'Learn technique, build fitness, and train with purpose in every session.',
                        'chips' => ['Boxing', 'Kickboxing', 'Fight conditioning'],
                    ],
                    'story' => [
                        'eyebrow' => 'Training focus',
                        'title' => 'From fundamentals to fight prep, every class has a clear path forward.',
                        'copy' => 'Train with expert coaches, sharpen technique, and build real fitness in a focused team environment.',
                        'points' => [
                            'Beginner-friendly fundamentals',
                            'Technique and pad-work sessions',
                            'Conditioning that builds real stamina',
                        ],
                    ],
                    'classes' => [
                        'eyebrow' => 'Live classes',
                        'title' => 'Boxing, kickboxing, and conditioning classes running all week.',
                        'copy' => 'Check the next sessions fast and choose the class that matches your level and goals.',
                        'empty_state' => 'Upcoming sessions will appear here soon.',
                    ],
                    'memberships' => [
                        'eyebrow' => 'Membership plans',
                        'title' => 'Membership plans built for serious training.',
                        'copy' => 'Choose your access level, lock in coaching support, and stay consistent week after week.',
                    ],
                ],
                'classes' => [
                    'hero' => [
                        'badge' => 'Fight timetable',
                        'eyebrow' => 'Combat timetable',
                        'cta_label' => 'Choose your class',
                        'chips' => ['Technique', 'Conditioning', 'All levels'],
                        'note' => 'Find today\'s classes fast and choose the right session for your level.',
                    ],
                    'board' => [
                        'heading' => 'Technique, conditioning, and sparring sessions in one clear timetable.',
                        'copy' => 'Browse upcoming classes in seconds and lock in your next session.',
                    ],
                    'editorial' => [
                        'eyebrow' => 'Why members love it',
                        'copy' => 'Class names, times, and locations are easy to scan so booking feels effortless.',
                    ],
                    'schedule' => [
                        'note' => 'See the pace and energy of the gym before you step onto the floor.',
                    ],
                ],
                'memberships' => [
                    'hero' => [
                        'badge' => 'Fight memberships',
                        'cta_label' => 'See memberships',
                        'chips' => ['Starter plans', 'Most popular option', 'Team culture'],
                        'note' => 'Start with our most popular plan, then compare every option at a glance.',
                    ],
                    'editorial' => [
                        'eyebrow' => 'Plan benefits',
                        'title' => 'Choose the plan that keeps you training, improving, and showing up.',
                        'copy' => 'Each membership tier is built around coaching access, class frequency, and long-term progress.',
                    ],
                    'feature' => [
                        'note' => 'See the coaching environment behind every membership tier.',
                    ],
                    'callout' => [
                        'copy' => 'Start with the featured tier or choose the option that fits your weekly schedule.',
                    ],
                ],
                'contact' => [
                    'hero' => [
                        'badge' => 'Contact the gym',
                        'eyebrow' => 'Visit us',
                        'cta_label' => 'Send enquiry',
                        'chips' => ['Book your first class', 'Call the team', 'Find the gym'],
                    ],
                ],
            ],
            'wellness' => [
                'home' => [
                    'hero' => [
                        'badge' => 'Wellness and recovery',
                        'eyebrow' => 'Wellness club',
                        'note' => 'A premium space for training, recovery, and long-term wellbeing.',
                        'chips' => ['Recovery focus', 'Expert coaching', 'Calm atmosphere'],
                    ],
                    'story' => [
                        'eyebrow' => 'Atmosphere',
                        'title' => 'A calm, premium space for training, recovery, and wellbeing.',
                        'copy' => 'Thoughtful coaching and restorative services help members feel stronger, balanced, and consistent.',
                        'points' => [
                            'Guided training and recovery support in one membership',
                            'A peaceful atmosphere that still keeps goals on track',
                            'Clear plans, class times, and contact details for easy booking',
                        ],
                    ],
                    'classes' => [
                        'eyebrow' => 'Upcoming classes',
                        'title' => 'Explore upcoming classes and recovery sessions in seconds.',
                        'copy' => 'Stay on track with a clear schedule for guided movement, strength, and recovery.',
                        'empty_state' => 'New sessions are coming soon.',
                    ],
                    'memberships' => [
                        'eyebrow' => 'Membership plans',
                        'title' => 'Membership plans tailored to your routine and recovery goals.',
                        'copy' => 'Compare benefits clearly and choose the tier that supports your training lifestyle.',
                    ],
                    'callout' => [
                        'copy' => 'Members stay for the calm environment, expert care, and results they can feel.',
                    ],
                ],
                'classes' => [
                    'hero' => [
                        'badge' => 'Wellness sessions',
                        'eyebrow' => 'Wellness classes',
                        'cta_label' => 'Explore schedule',
                        'chips' => ['Guided sessions', 'Recovery focus', 'Balanced pace'],
                        'note' => 'View upcoming guided sessions and book the class that fits your pace.',
                    ],
                    'board' => [
                        'heading' => 'A clear weekly timetable for classes, recovery, and reset.',
                        'copy' => 'Browse quickly on mobile or desktop and choose the right session for your day.',
                    ],
                    'editorial' => [
                        'title' => 'Simple, clear scheduling for a calmer routine.',
                        'copy' => 'See class names, times, and locations at a glance, then book with confidence.',
                    ],
                    'schedule' => [
                        'note' => 'A preview of the studio environment behind every guided session.',
                    ],
                    'callout' => [
                        'copy' => 'Every class is presented clearly so planning feels effortless.',
                    ],
                ],
                'memberships' => [
                    'hero' => [
                        'badge' => 'Wellness memberships',
                        'eyebrow' => 'Membership plans',
                        'cta_label' => 'See memberships',
                        'chips' => ['Featured plan', 'Member benefits', 'Holistic support'],
                        'note' => 'Start with our featured plan, then compare every membership with ease.',
                    ],
                    'feature' => [
                        'note' => 'See the premium wellness spaces that come with each membership tier.',
                    ],
                    'callout' => [
                        'copy' => 'Choose the recommended tier or compare every option side by side.',
                    ],
                    'editorial' => [
                        'eyebrow' => 'Membership value',
                        'title' => 'Choose the plan that supports training, recovery, and everyday wellbeing.',
                        'copy' => 'Each tier combines coaching access, class options, and recovery benefits.',
                    ],
                ],
                'contact' => [
                    'hero' => [
                        'badge' => 'Get in touch',
                        'eyebrow' => 'Visit the club',
                        'cta_label' => 'Call us',
                        'chips' => ['Plan your visit', 'Membership help', 'Find the club'],
                    ],
                    'details' => [
                        'title' => 'Everything you need before your first visit.',
                        'copy' => 'Contact the team, find the club, and plan your arrival in minutes.',
                    ],
                ],
            ],
            default => [],
        };

        return array_replace_recursive($common, $overrides);
    }
}
