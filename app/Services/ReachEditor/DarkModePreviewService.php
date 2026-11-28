<?php

namespace App\Services\ReachEditor;

class DarkModePreviewService
{
    public function __construct(protected HtmlRendererService $renderer)
    {
    }

    public function render(array $design): string
    {
        $html = $this->renderer->render($design);
        $html = $this->withDarkBodyClass($html);

        $styles = <<<'HTML'
<style id="mc-dark-preview-styles">
  html, body {
    background-color: #0b1120 !important;
    color: #e2e8f0 !important;
    color-scheme: dark;
  }
  body.mc-dark-preview {
    background-color: #0b1120 !important;
    color: #e2e8f0 !important;
  }
  body.mc-dark-preview > table[role="presentation"] {
    background-color: #0f172a !important;
  }
  body.mc-dark-preview table,
  body.mc-dark-preview td,
  body.mc-dark-preview th,
  body.mc-dark-preview div,
  body.mc-dark-preview p,
  body.mc-dark-preview span,
  body.mc-dark-preview li,
  body.mc-dark-preview h1,
  body.mc-dark-preview h2,
  body.mc-dark-preview h3,
  body.mc-dark-preview h4,
  body.mc-dark-preview h5,
  body.mc-dark-preview h6 {
    color: inherit !important;
  }
  body.mc-dark-preview a {
    color: #93c5fd !important;
  }
  body.mc-dark-preview img {
    opacity: 0.96;
  }
</style>
HTML;

        return str_replace('</head>', $styles . '</head>', $html);
    }

    protected function withDarkBodyClass(string $html): string
    {
        return str_replace('<body>', '<body class="mc-dark-preview">', $html);
    }
}
