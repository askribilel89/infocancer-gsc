<?php

namespace App\Tests;

use App\Service\Ai\AiRapportHtmlRenderer;
use PHPUnit\Framework\TestCase;

final class AiRapportHtmlRendererTest extends TestCase
{
    public function testEmbeddedHtmlBlocksKeepContentWithoutMarkdownFences(): void
    {
        $html = (new AiRapportHtmlRenderer())->toHtml(<<<'REPORT'
Introduction
    ```html
    <ul><li>Premier point</li></ul>
    ```
Exemple de `title`
```HTML
<table><tr><td>Résultat</td></tr></table>
```
Conclusion
REPORT);
        self::assertStringNotContainsString('```', $html);
        self::assertStringNotContainsString('html', strtolower($html));
        self::assertStringContainsString('<ul><li>Premier point</li></ul>', $html);
        self::assertStringContainsString('<code>title</code>', $html);
        self::assertStringContainsString('<table><tr><td>Résultat</td></tr></table>', $html);
        self::assertStringContainsString('Conclusion', $html);
    }
}
