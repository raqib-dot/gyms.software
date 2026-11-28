<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2).'/tools/i18n/blade-ui-detector.php';

class BladeI18nDetectorTest extends TestCase
{
    #[DataProvider('translatedMarkup')]
    public function test_translated_expressions_and_bound_attributes_are_not_literal_ui(string $line): void
    {
        $this->assertFalse(looksLikeHardcodedUiString($line), $line);
    }

    public static function translatedMarkup(): array
    {
        return [
            'translated array output' => ['<h1>{{ $copy[\'hero\'][\'title\'] }}</h1>'],
            'raw translated output' => ['<p>{!! $copy[\'description\'] !!}</p>'],
            'multiple translated outputs' => ['<h2>{{ $index + 1 }}. {{ $copy[\'title\'] }}</h2>'],
            'dynamic label' => ['<a aria-label="{{ $copy[\'link\'] }}: {{ $copy[\'title\'] }}"></a>'],
            'bound title' => [':title="$copy[\'title\']"'],
            'bound image alt' => [':image-alt="$copy[\'title\']"'],
            'bound title on component' => ['<x-card :title="$copy[\'title\']" />'],
            'translated helper' => ['<p>{{ __(\'marketing.title\') }}</p>'],
            'translated choice' => ['<p>{{ trans_choice(\'marketing.members\', $count) }}</p>'],
            'translated facade' => ['<p>{{ Lang::get(\'marketing.title\') }}</p>'],
            'translation directive' => ['<p>@lang(\'marketing.title\')</p>'],
            'nested translation directive' => ['<p>@lang($key, [\'count\' => count($members)])</p>'],
            'loop around translated text' => ['<ul>@foreach($copy[\'notes\'] as $note)<li>{{ $note }}</li>@endforeach</ul>'],
            'included icon' => ['<span>@include(\'partials.icons.\'.$category[\'icon\'])</span>'],
            'conditional translated text' => ['<h2>{{ $copy[\'title\'] }} @if(isset($copy[\'highlight\']))<span>{{ $copy[\'highlight\'] }}</span>@endif</h2>'],
            'parenthesis inside translation key' => ['<p>@lang(\'messages.title(\')</p>'],
            'Blade comment' => ['{{-- This comment is not visible UI. --}}'],
            'translated PHP label' => [<<<'PHP'
return '<span class="pr-check" aria-label="'.e(__('pricing-page.included')).'">&#10003;</span>';
PHP],
            'translated PHP label with symbol entity' => [<<<'PHP'
return '<span class="pr-dash" aria-label="'.e(__('pricing-page.not_included')).'">&mdash;</span>';
PHP],
            'symbol entities' => ['<span>&mdash; &#10003; &nbsp;</span>'],
        ];
    }

    #[DataProvider('literalMarkup')]
    public function test_literal_ui_is_detected_even_alongside_translated_expressions(string $line): void
    {
        $this->assertTrue(looksLikeHardcodedUiString($line), $line);
    }

    public static function literalMarkup(): array
    {
        return [
            'HTML text' => ['<p>Manage your gym</p>'],
            'title' => ['<button title="Open report"></button>'],
            'aria label' => ['<button aria-label="Open report"></button>'],
            'placeholder' => ['<input placeholder="Search members">'],
            'alt text' => ['<img alt="Gym dashboard">'],
            'component image alt' => ['<x-card image-alt="Gym dashboard" />'],
            'literal prefix' => ['<p>Welcome {{ $copy[\'title\'] }}</p>'],
            'literal suffix' => ['<p>{{ $copy[\'title\'] }} for your gym</p>'],
            'literal sibling' => ['<p>{{ $copy[\'title\'] }}</p><span>Details</span>'],
            'mixed attribute' => ['<button title="{{ $copy[\'title\'] }} details"></button>'],
            'bound attribute and literal label' => ['<x-card :title="$copy[\'title\']" aria-label="Open report" />'],
            'bound attribute and literal text' => ['<x-card :title="$copy[\'title\']">Open report</x-card>'],
            'helper and literal text' => ['<p>{{ __(\'marketing.title\') }} details</p>'],
            'directive and literal text' => ['<p>@lang(\'marketing.title\') details</p>'],
            'conditional and literal text' => ['@if ($show) <span>Details</span> @endif'],
            'comment and literal text' => ['{{-- Hidden comment --}} <span>Details</span>'],
            'JavaScript textContent' => ['node.textContent = "Report ready";'],
            'JavaScript innerText' => ['node.innerText = \'Report ready\';'],
            'translated PHP label with literal suffix' => [<<<'PHP'
return '<span aria-label="'.e(__('pricing-page.included')).' details">&mdash;</span>';
PHP],
            'translated PHP label with literal text' => [<<<'PHP'
return '<span aria-label="'.e(__('pricing-page.included')).'">Included</span>';
PHP],
            'escaped literal PHP label' => [<<<'PHP'
return '<span aria-label="'.e('Included').'">&#10003;</span>';
PHP],
        ];
    }
}
