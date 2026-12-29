<?php

namespace App\Service\Ai;

/**
 * Convertit un rapport IA (Markdown + HTML autorisé) en HTML affichable.
 */
class AiRapportHtmlRenderer
{
    public function toHtml(string $text): string
    {
        $text = AiSystemPromptProvider::normalize($text);
        if ('' === $text) {
            return '';
        }

        if (preg_match('/^```(?:markdown|md|html)?\s*(.*?)\s*```$/s', $text, $m)) {
            $text = trim($m[1]);
        }

        // Gemini peut aussi entourer chaque liste ou tableau au milieu du rapport.
        $text = preg_replace('/^\h*```\h*(?:html|markdown|md)?\h*$/im', '', $text) ?? $text;

        $placeholders = [];
        $text = preg_replace_callback(
            '/<(table|ul|ol|pre)\b[^>]*>.*?<\/\1>/is',
            function (array $m) use (&$placeholders): string {
                $key = '<!--AIHTML'.\count($placeholders).'-->';
                $placeholders[$key] = $this->sanitizeHtml($m[0]);

                return $key;
            },
            $text
        );

        $html = $this->markdownToHtml((string) $text);

        return strtr($html, $placeholders);
    }

    private function markdownToHtml(string $md): string
    {
        $lines = explode("\n", $md);
        $out = [];
        $i = 0;
        $n = \count($lines);

        while ($i < $n) {
            $line = $lines[$i];
            $trim = trim($line);

            if ('' === $trim) {
                ++$i;
                continue;
            }

            if (str_starts_with($trim, '<!--AIHTML')) {
                $out[] = $trim;
                ++$i;
                continue;
            }

            if (preg_match('/^(#{1,4})\s+(.+)$/', $trim, $m)) {
                $level = \strlen($m[1]);
                $out[] = sprintf('<h%d>%s</h%d>', $level + 2, $this->inline($m[2]), $level + 2);
                ++$i;
                continue;
            }

            if (preg_match('/^(\*\*\*|---|___)\s*$/', $trim)) {
                $out[] = '<hr>';
                ++$i;
                continue;
            }

            if (str_starts_with($trim, '|') && str_contains($trim, '|')) {
                $tableLines = [];
                while ($i < $n && str_starts_with(trim($lines[$i]), '|')) {
                    $tableLines[] = trim($lines[$i]);
                    ++$i;
                }
                $tableHtml = $this->markdownTable($tableLines);
                if (null !== $tableHtml) {
                    $out[] = $tableHtml;
                    continue;
                }
                foreach ($tableLines as $tableLine) {
                    $out[] = '<p>'.$this->inline($tableLine).'</p>';
                }
                continue;
            }

            if (preg_match('/^[-*]\s+(.+)$/', $trim, $m)) {
                $items = [];
                while ($i < $n && preg_match('/^[-*]\s+(.+)$/', trim($lines[$i]), $item)) {
                    $items[] = '<li>'.$this->inline($item[1]).'</li>';
                    ++$i;
                }
                $out[] = '<ul>'.implode('', $items).'</ul>';
                continue;
            }

            if (preg_match('/^\d+[.)]\s+(.+)$/', $trim, $m)) {
                $items = [];
                while ($i < $n && preg_match('/^\d+[.)]\s+(.+)$/', trim($lines[$i]), $item)) {
                    $items[] = '<li>'.$this->inline($item[1]).'</li>';
                    ++$i;
                }
                $out[] = '<ol>'.implode('', $items).'</ol>';
                continue;
            }

            $para = [$trim];
            ++$i;
            while ($i < $n) {
                $next = trim($lines[$i]);
                if ('' === $next
                    || str_starts_with($next, '#')
                    || str_starts_with($next, '<!--AIHTML')
                    || preg_match('/^[-*]\s+/', $next)
                    || preg_match('/^\d+[.)]\s+/', $next)
                    || str_starts_with($next, '|')
                ) {
                    break;
                }
                $para[] = $next;
                ++$i;
            }
            $out[] = '<p>'.$this->inline(implode(' ', $para)).'</p>';
        }

        return implode("\n", $out);
    }

    /**
     * @param list<string> $lines
     */
    private function markdownTable(array $lines): ?string
    {
        if (\count($lines) < 2) {
            return null;
        }

        $rows = [];
        foreach ($lines as $index => $line) {
            $line = trim($line, "| \t");
            if (preg_match('/^:?-{3,}:?(\s*\|\s*:?-{3,}:?)*$/', $line)) {
                continue;
            }
            $cells = array_map(fn (string $c): string => $this->inline(trim($c)), explode('|', $line));
            $rows[] = ['header' => 0 === $index, 'cells' => $cells];
        }

        if ($rows === []) {
            return null;
        }

        $html = ['<table>'];
        $thead = $rows[0]['header'] ?? false;
        if ($thead) {
            $html[] = '<thead><tr>';
            foreach ($rows[0]['cells'] as $cell) {
                $html[] = '<th>'.$cell.'</th>';
            }
            $html[] = '</tr></thead><tbody>';
            array_shift($rows);
        } else {
            $html[] = '<tbody>';
        }
        foreach ($rows as $row) {
            $html[] = '<tr>';
            foreach ($row['cells'] as $cell) {
                $html[] = '<td>'.$cell.'</td>';
            }
            $html[] = '</tr>';
        }
        $html[] = '</tbody></table>';

        return implode('', $html);
    }

    private function inline(string $text): string
    {
        $text = htmlspecialchars($text, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $text = preg_replace('/`([^`]+)`/', '<code>$1</code>', $text) ?? $text;
        $text = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $text) ?? $text;
        $text = preg_replace('/(?<!\*)\*(?!\*)(.+?)(?<!\*)\*(?!\*)/', '<em>$1</em>', $text) ?? $text;
        $text = preg_replace_callback(
            '/\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)/',
            static function (array $m): string {
                $href = htmlspecialchars($m[2], \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

                return '<a href="'.$href.'" target="_blank" rel="noopener noreferrer">'.$m[1].'</a>';
            },
            $text
        ) ?? $text;

        return $text;
    }

    private function sanitizeHtml(string $html): string
    {
        $allowed = '<table><thead><tbody><tfoot><tr><th><td><caption><colgroup><col>'
            .'<ul><ol><li><p><br><strong><b><em><i><code><pre><h2><h3><h4>'
            .'<blockquote><hr><a>';
        $clean = strip_tags($html, $allowed);
        $clean = preg_replace('/\s+on\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $clean) ?? $clean;
        $clean = preg_replace('/\s+style\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $clean) ?? $clean;
        $clean = preg_replace('/href\s*=\s*["\']?\s*(javascript:|data:)/i', 'href="#"', $clean) ?? $clean;

        return $clean;
    }
}
