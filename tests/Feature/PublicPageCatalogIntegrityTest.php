<?php

namespace Tests\Feature;

use App\Services\LocaleResolver;
use Tests\TestCase;

class PublicPageCatalogIntegrityTest extends TestCase
{
    public function test_public_page_catalogs_do_not_fall_back_to_english_prose(): void
    {
        $normalize = static fn (string $text): string => mb_strtolower(preg_replace('/[^\p{L}\p{N}]/u', '', preg_replace('/:(?:open|close)_\d+:/', '', $text)));
        foreach (app(LocaleResolver::class)->supportedLocales() as $locale) {
            if ($locale === 'en') {
                continue;
            }
            foreach (['home-page', 'resources-page', 'customers-page'] as $group) {
                $source = (require lang_path('en/'.$group.'.php'))['text'];
                $copy = (require lang_path($locale.'/'.$group.'.php'))['text'];
                foreach ($source as $key => $value) {
                    if (strlen($value) > 60) {
                        $this->assertNotSame($normalize($value), $normalize($copy[$key]), $locale.'/'.$group.': '.$key);
                    }
                }
            }
        }
    }

    public function test_rich_translations_keep_link_labels_and_balanced_markup(): void
    {
        foreach (app(LocaleResolver::class)->supportedLocales() as $locale) {
            $catalog = array_replace(
                (require lang_path($locale.'/resources-page.php'))['text'],
                (require lang_path($locale.'/customers-page.php'))['text'],
            );
            foreach ($catalog as $source => $translated) {
                $this->assertDoesNotMatchRegularExpression('/:open_(\d+):\s*:close_\1:/', $translated, $locale.': '.$source);
                preg_match_all('/:(open|close)_(\d+):/', $translated, $matches, PREG_SET_ORDER);
                $stack = [];
                foreach ($matches as $match) {
                    if (! str_contains($source, ':close_'.$match[2].':')) {
                        continue; // Standalone source tags such as <br> have no closing token.
                    }
                    if ($match[1] === 'open') {
                        $stack[] = $match[2];
                    } else {
                        $this->assertSame(array_pop($stack), $match[2], $locale.': '.$source);
                    }
                }
                $this->assertSame([], $stack, $locale.': '.$source);
                foreach (['Basic', 'Scale', 'Pro'] as $plan) {
                    if (preg_match('/\b'.$plan.'\b/', $source)) {
                        $this->assertStringContainsString($plan, $translated, $locale.': '.$source);
                    }
                }
            }
        }
    }

    public function test_resources_page_highlights_wrap_words_in_every_locale(): void
    {
        $heading = 'Help and insights for :open_1:running your gym.:close_1:';
        // Each locale's word for "gym": the heading highlights the phrase about running one.
        $gymWords = [
            'en' => 'gym', 'ar' => 'ناد', 'de' => 'Fitnessstudio', 'es' => 'gimnasio', 'fr' => 'salle de sport',
            'hi' => 'जिम', 'id' => 'gym', 'it' => 'palestra', 'ja' => 'ジム', 'ko' => '체육관', 'ms' => 'gim',
            'nl' => 'sportschool', 'pt_BR' => 'academia', 'th' => 'ยิม', 'vi' => 'phòng tập',
            'zh_CN' => '健身房', 'zh_TW' => '健身房',
        ];
        $failures = [];
        foreach (app(LocaleResolver::class)->supportedLocales() as $locale) {
            $catalog = (require lang_path($locale.'/resources-page.php'))['text'];
            foreach ($catalog as $source => $translated) {
                // A marker translated as if it were a noun leaves a highlight around bare punctuation,
                // or a hyphen hanging off the marker ("den täglichen :open_1:-Betrieb").
                preg_match_all('/:open_(\d+):(.*?):close_\1:/us', $translated, $highlights);
                foreach ($highlights[2] as $highlight) {
                    if (! preg_match('/[\p{L}\p{N}]/u', $highlight)) {
                        $failures[] = $locale.' highlights no words: '.$translated;
                    }
                }
                if (preg_match('/:(?:open|close)_\d+:-\p{L}/u', $translated)) {
                    $failures[] = $locale.' leaves a hanging hyphen: '.$translated;
                }
            }
            preg_match('/:open_1:(.*?):close_1:/us', $catalog[$heading], $highlight);
            if (! str_contains($highlight[1] ?? '', $gymWords[$locale])) {
                $failures[] = $locale.' heading does not highlight the gym phrase: '.$catalog[$heading];
            }
        }
        $this->assertSame([], $failures);
    }
}
