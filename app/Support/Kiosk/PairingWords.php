<?php

namespace App\Support\Kiosk;

/**
 * Words a kiosk pairing key is built from. Chosen to be short, common,
 * easy to spell and hard to mishear across a reception desk: no homophones
 * (no pair/pear), no plurals next to singulars, no words that differ by one
 * letter. 248 words → three words give ~15 million combinations, which with
 * a 15-minute lifetime and rate limiting is plenty for a code nobody guesses.
 */
final class PairingWords
{
    public const WORDS_PER_KEY = 3;

    /** @var list<string> */
    public const WORDS = [
        'acorn', 'amber', 'anchor', 'apple', 'arrow', 'atlas', 'autumn', 'bacon',
        'badge', 'bagel', 'banjo', 'basil', 'beach', 'berry', 'bison', 'blade',
        'bloom', 'bonus', 'brave', 'bread', 'brick', 'bronze', 'brush', 'cabin',
        'cactus', 'camel', 'candy', 'canoe', 'carbon', 'cargo', 'castle', 'cedar',
        'cello', 'chalk', 'cherry', 'chess', 'chili', 'cider', 'circus', 'cliff',
        'cloud', 'clover', 'cobalt', 'cocoa', 'comet', 'copper', 'coral', 'cotton',
        'crane', 'cream', 'crown', 'cycle', 'daisy', 'dance', 'delta', 'denim',
        'disco', 'dolphin', 'dragon', 'drum', 'eagle', 'earth',
        'engine', 'fable', 'falcon', 'feather', 'fern', 'fiddle', 'field', 'flame',
        'flute', 'forest', 'fossil', 'fox', 'frost', 'galaxy', 'garden', 'gecko',
        'giant', 'ginger', 'glacier', 'globe', 'gold', 'granite', 'grape', 'gravy',
        'guitar', 'hammer', 'harbor', 'harp', 'hazel', 'helmet', 'honey', 'hotel',
        'igloo', 'indigo', 'iron', 'island', 'ivory', 'jacket', 'jaguar', 'jelly',
        'jewel', 'jungle', 'kayak', 'kettle', 'kiwi', 'koala', 'ladder', 'lagoon',
        'lantern', 'laser', 'lemon', 'lily', 'lion', 'lizard', 'llama', 'lobster',
        'lotus', 'magnet', 'mango', 'maple', 'marble', 'meadow', 'melon',
        'meteor', 'mint', 'mirror', 'mocha', 'monkey', 'moose', 'motor', 'mural',
        'muffin', 'nickel', 'ninja', 'noodle', 'nutmeg', 'oasis', 'ocean', 'olive',
        'onion', 'opal', 'orbit', 'orchid', 'otter', 'oyster', 'paddle', 'panda',
        'papaya', 'parrot', 'pebble', 'pelican', 'penguin', 'pepper', 'piano',
        'pickle', 'pillow', 'pilot', 'pirate', 'pixel', 'planet', 'plaza', 'pocket',
        'polar', 'pony', 'poppy', 'potato', 'pretzel', 'pumpkin', 'puzzle', 'quartz',
        'rabbit', 'radar', 'radio', 'rainbow', 'raven', 'rhino', 'ribbon', 'river',
        'robin', 'robot', 'ruby', 'safari', 'salad', 'salmon',
        'sandal', 'scarf', 'shadow', 'shark', 'sheep', 'shell', 'silver', 'sketch',
        'sloth', 'spider', 'spoon', 'squid', 'stamp', 'statue', 'summer',
        'sunset', 'temple', 'tennis', 'thunder', 'ticket', 'tiger', 'toast',
        'tomato', 'topaz', 'torch', 'trumpet', 'tulip', 'tundra', 'tunnel', 'turtle',
        'umbrella', 'unicorn', 'valley', 'velvet', 'violin', 'volcano', 'waffle', 'walnut',
        'walrus', 'wheat', 'window', 'winter', 'yacht', 'yogurt',
        'zebra', 'zephyr', 'zinc', 'zipper', 'pearl', 'kiosk', 'lunar', 'ocelot',
        'velcro', 'nectar', 'domino', 'tractor', 'saffron', 'compass', 'humble', 'quiver',
        'magnolia', 'breeze',
    ];

    /**
     * A new random key, e.g. "amber-tiger-lamp".
     */
    public static function generate(): string
    {
        $words = [];
        while (count($words) < self::WORDS_PER_KEY) {
            $word = self::WORDS[random_int(0, count(self::WORDS) - 1)];
            if (! in_array($word, $words, true)) {
                $words[] = $word;
            }
        }

        return implode('-', $words);
    }

    /**
     * Staff type the key however they like ("Amber tiger LAMP", "amber, tiger,
     * lamp", "amber-tiger-lamp"): reduce it to the canonical form, or null
     * when it is not three words from the list.
     */
    public static function normalize(?string $input): ?string
    {
        $parts = preg_split('/[^a-z]+/', strtolower(trim((string) $input))) ?: [];
        $parts = array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));

        if (count($parts) !== self::WORDS_PER_KEY) {
            return null;
        }

        foreach ($parts as $part) {
            if (! in_array($part, self::WORDS, true)) {
                return null;
            }
        }

        return implode('-', $parts);
    }

    /**
     * Human form for screens: "amber tiger lamp".
     */
    public static function display(string $code): string
    {
        return str_replace('-', ' ', $code);
    }
}
