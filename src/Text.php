<?php
declare(strict_types=1);

namespace CithiBox;

/** Character sets, HTML-to-text and snippets. */
final class Text
{
    public static function toUtf8(string $s, ?string $charset): string
    {
        $cs = strtolower(trim((string) $charset, " \"'"));
        if (in_array($cs, ['', 'us-ascii', 'utf-8', 'utf8', 'unknown-8bit', 'default'], true)) {
            if (mb_check_encoding($s, 'UTF-8')) {
                return $s;
            }
            return $cs === '' || $cs === 'us-ascii' ? mb_convert_encoding($s, 'UTF-8', 'Windows-1252') : mb_scrub($s, 'UTF-8');
        }
        // Mail labelled Latin-1 is nearly always Windows-1252 in practice.
        $cs = ['iso-8859-1' => 'windows-1252', 'ks_c_5601-1987' => 'cp949', 'gb2312' => 'gb18030', 'x-sjis' => 'cp932', 'iso-8859-8-i' => 'iso-8859-8'][$cs] ?? $cs;
        $out = @iconv($cs, 'UTF-8//IGNORE', $s);
        if ($out === false || ($out === '' && $s !== '')) {
            try {
                $out = mb_convert_encoding($s, 'UTF-8', $cs);
            } catch (\ValueError) {
                $out = $s;
            }
        }
        return mb_scrub((string) $out, 'UTF-8');
    }

    /** Decodes a transfer encoding; tolerates input that was cut off part-way. */
    public static function decode(string $s, string $encoding): string
    {
        switch (strtolower($encoding)) {
            case 'base64':
                $s = preg_replace('~[^A-Za-z0-9+/]~', '', $s);
                return (string) base64_decode(substr($s, 0, strlen($s) - strlen($s) % 4));
            case 'quoted-printable':
                return quoted_printable_decode(preg_replace('/=[0-9A-F]?$/i', '', $s));
            default:
                return $s;
        }
    }

    public static function fromHtml(string $h): string
    {
        $h = preg_replace('~<!--.*?(-->|$)~s', '', $h) ?? $h;
        $h = preg_replace('~<(head|style|script|title|template)\b.*?(</\1\s*>|$)~is', ' ', $h) ?? $h;
        $h = preg_replace('/\s+/u', ' ', $h) ?? $h;
        $h = preg_replace('~<li\b[^>]*>~i', "\n• ", $h);
        $h = preg_replace('~<(br|/p|/div|/tr|/h[1-6]|/blockquote|/table)\b[^>]*>~i', "\n", $h);
        $h = preg_replace('~<[^>]*(>|$)~', '', $h);
        $h = html_entity_decode($h, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $h = preg_replace('/[^\S\n]+/u', ' ', $h) ?? $h;
        $h = preg_replace('/ *\n */u', "\n", $h) ?? $h;
        return trim(preg_replace('/\n{3,}/', "\n\n", $h));
    }

    /** One line of preview. Quoted replies and invisible filler are dropped. */
    public static function snippet(string $text): string
    {
        $lines = [];
        foreach (explode("\n", $text) as $l) {
            if (preg_match('/^\s*>/', $l)) {
                continue;
            }
            if ($lines && preg_match('/^\s*(On\b.{5,200}\bwrote:|.{5,200}লিখেছেন:|-{3,}\s*(Original|Forwarded) )/u', $l)) {
                break;
            }
            if (trim($l) !== '') {
                $lines[] = $l;
            }
        }
        $s = implode(' ', $lines);
        // Newsletters pad previews with runs of zero-width characters. Single ones are left alone:
        // Bangla conjuncts depend on U+200C and U+200D.
        $s = preg_replace('/(?:[\x{200B}-\x{200F}\x{034F}\x{FEFF}\x{00AD}\x{2007}]\s*){2,}/u', ' ', $s) ?? $s;
        $s = trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
        return mb_substr($s, 0, 220);
    }

    /** Plain text as HTML, with the quoted tail of a reply marked so it can be folded away. */
    public static function plainToHtml(string $t): string
    {
        $t = str_replace("\r\n", "\n", $t);
        if (preg_match('/\n((?:On [^\n]{5,200}(?:\n[^\n>]{0,100})?wrote:|[^\n]{5,200}লিখেছেন:)[ \t]*\n\s*)?(>[^\n]*(?:\n|$)\s*)+$/u', $t, $m, PREG_OFFSET_CAPTURE) && trim(substr($t, 0, $m[0][1])) !== '') {
            return self::linkify(rtrim(substr($t, 0, $m[0][1]))) . '<div class="cb-quote">' . self::linkify(trim($m[0][0])) . '</div>';
        }
        return self::linkify($t);
    }

    private static function linkify(string $t): string
    {
        $h = htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $h = preg_replace('~\b(https?://[^\s<>"\']*[^\s<>"\'.,;:!?)\]])~iu', '<a href="$1">$1</a>', $h) ?? $h;
        $h = preg_replace('~(?<![\w./@:+-])([\w.+-]+@[\w-]+(?:\.[\w-]+)+)(?![^<]*</a>)~u', '<a href="mailto:$1">$1</a>', $h) ?? $h;
        return '<div style="white-space:pre-wrap">' . $h . '</div>';
    }
}
