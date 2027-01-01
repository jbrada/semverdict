<?php

declare(strict_types=1);

namespace Jbrada\Semverdict\Support;

use Symfony\Component\Console\Formatter\OutputFormatter;

final class Text
{
    /**
     * Makes text that originates from a repository or an analyzed package safe
     * to print: control characters (terminal escape sequences) are replaced and
     * console markup is escaped, so it can neither drive the terminal nor
     * restyle or swallow parts of the report.
     */
    public static function forConsole(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');

        return OutputFormatter::escape(preg_replace('/[^\P{Cc}\n\t]/u', '?', $text) ?? '');
    }
}
