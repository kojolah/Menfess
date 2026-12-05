<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Imagick;
use ImagickDraw;
use ImagickPixel;
use Throwable;

class MenfessTextLayout
{
    private const EMOJI_PATTERN = '/[\x{200D}\x{FE0F}\x{20E3}\x{1F3FB}-\x{1F3FF}]|\p{Extended_Pictographic}/u';

    private static bool $missingEmojiFontLogged = false;

    /** @var array<string, int> */
    private static array $emojiStrikeCache = [];

    /**
     * Paginate text into slides while preserving newlines and blank lines between paragraphs.
     *
     * @return array<int, string>
     */
    public static function paginate(string $body, int $maxLength = 360): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", trim($body));
        if ($normalized === '') {
            return [''];
        }

        if (mb_strlen($normalized, 'UTF-8') <= $maxLength) {
            return [$normalized];
        }

        $pages = [];
        $current = null;

        foreach (explode("\n", $normalized) as $line) {
            if ($current === null) {
                if ($line === '') {
                    continue;
                }

                if (mb_strlen($line, 'UTF-8') <= $maxLength) {
                    $current = $line;
                } else {
                    foreach (self::splitLongLine($line, $maxLength) as $chunk) {
                        if ($current === null) {
                            $current = $chunk;
                        } else {
                            $pages[] = $current;
                            $current = $chunk;
                        }
                    }
                }

                continue;
            }

            $candidate = $current."\n".$line;
            if (mb_strlen($candidate, 'UTF-8') <= $maxLength) {
                $current = $candidate;

                continue;
            }

            $trimmedPage = trim($current, "\n");
            if ($trimmedPage !== '') {
                $pages[] = $trimmedPage;
            }

            $current = null;
            if ($line === '') {
                continue;
            }

            if (mb_strlen($line, 'UTF-8') <= $maxLength) {
                $current = $line;
            } else {
                foreach (self::splitLongLine($line, $maxLength) as $chunk) {
                    if ($current === null) {
                        $current = $chunk;
                    } else {
                        $pages[] = $current;
                        $current = $chunk;
                    }
                }
            }
        }

        if ($current !== null) {
            $trimmedPage = trim($current, "\n");
            if ($trimmedPage !== '') {
                $pages[] = $trimmedPage;
            }
        }

        return $pages ?: [''];
    }

    /** @return array{font_size: int, lines: array<int, string>, line_height: float, height: float} */
    public function fit(
        Imagick $image,
        string $text,
        string $font,
        int $maximumWidth,
        int $maximumHeight,
        int $startingSize,
        int $minimumSize,
        float $lineHeight = 1.42,
        ?string $emojiFont = null,
    ): array {
        $normalized = str_replace(["\r\n", "\r"], "\n", $text);

        for ($fontSize = $startingSize; $fontSize >= $minimumSize; $fontSize--) {
            $draw = $this->drawSettings($font, $fontSize);
            $emojiDraw = $emojiFont ? $this->drawSettings($emojiFont, $fontSize) : null;
            $lines = $this->wrap($image, $draw, $emojiDraw, $normalized, $maximumWidth, $fontSize);
            $rowHeight = $fontSize * $lineHeight;
            if (count($lines) * $rowHeight <= $maximumHeight) {
                return [
                    'font_size' => $fontSize,
                    'lines' => $lines,
                    'line_height' => $rowHeight,
                    'height' => count($lines) * $rowHeight,
                ];
            }
        }

        $draw = $this->drawSettings($font, $minimumSize);
        $emojiDraw = $emojiFont ? $this->drawSettings($emojiFont, $minimumSize) : null;
        $lines = $this->wrap($image, $draw, $emojiDraw, $normalized, $maximumWidth, $minimumSize);

        return [
            'font_size' => $minimumSize,
            'lines' => $lines,
            'line_height' => $minimumSize * $lineHeight,
            'height' => count($lines) * $minimumSize * $lineHeight,
        ];
    }

    /** @param array<int, string> $lines */
    public function draw(
        Imagick $image,
        array $lines,
        string $font,
        int $fontSize,
        string $color,
        int $x,
        int $top,
        float $lineHeight,
        ?string $emojiFont = null,
    ): void {
        $draw = $this->drawSettings($font, $fontSize);
        $draw->setFillColor($color);
        $metrics = $image->queryFontMetrics($draw, 'Ag');
        $baselineOffset = (float) ($metrics['ascender'] ?? $fontSize);
        $emojiDraw = $emojiFont ? $this->drawSettings($emojiFont, $fontSize) : null;
        if ($emojiDraw) {
            $emojiDraw->setFillColor($color);
        }

        foreach ($lines as $index => $line) {
            if ($line === '') {
                continue;
            }

            $baselineY = (int) round($top + $baselineOffset + ($index * $lineHeight));
            $cursorX = (float) $x;

            foreach ($this->segmentRuns($line) as $segment) {
                if ($segment['text'] === '') {
                    continue;
                }

                if ($segment['is_emoji']) {
                    $advance = $this->drawEmojiSegment(
                        $image,
                        $draw,
                        $emojiDraw,
                        $emojiFont,
                        $segment['text'],
                        (int) round($cursorX),
                        $baselineY,
                        $fontSize,
                    );
                    $cursorX += $advance;

                    continue;
                }

                $image->annotateImage($draw, (int) round($cursorX), $baselineY, 0, $segment['text']);
                $cursorX += $this->safeTextWidth($image, $draw, $segment['text']);
            }
        }
    }

    private function drawEmojiSegment(
        Imagick $image,
        ImagickDraw $fallbackDraw,
        ?ImagickDraw $emojiDraw,
        ?string $emojiFont,
        string $emoji,
        int $x,
        int $baselineY,
        int $fontSize,
    ): float {
        if ($emojiDraw !== null && $emojiFont !== null) {
            try {
                $width = $this->safeTextWidth($image, $emojiDraw, $emoji);
                if ($width > 0.0) {
                    $image->annotateImage($emojiDraw, $x, $baselineY, 0, $emoji);

                    return $width;
                }
            } catch (Throwable) {
                // Fall back to bitmap-strike rendering below for CBDT/CBLC fonts like NotoColorEmoji.
            }

            $compositedWidth = $this->compositeBitmapEmoji($image, $emojiFont, $emoji, $x, $baselineY, $fontSize);
            if ($compositedWidth > 0.0) {
                return $compositedWidth;
            }
        }

        if ($emojiFont === null && ! self::$missingEmojiFontLogged) {
            self::$missingEmojiFontLogged = true;
            Log::warning('No emoji font found for Imagick text renderer; falling back to primary font.');
        }

        $image->annotateImage($fallbackDraw, $x, $baselineY, 0, $emoji);

        return max((float) $fontSize, $this->safeTextWidth($image, $fallbackDraw, $emoji));
    }

    private function compositeBitmapEmoji(
        Imagick $canvas,
        string $emojiFont,
        string $emoji,
        int $x,
        int $baselineY,
        int $fontSize,
    ): float {
        $strikeSize = $this->resolveEmojiStrikeSize($emojiFont, $fontSize);
        if ($strikeSize === null) {
            return 0.0;
        }

        $tempSize = max(160, $strikeSize * 2);
        $temp = new Imagick;

        try {
            $temp->newImage($tempSize, $tempSize, new ImagickPixel('transparent'), 'png');
            $draw = $this->drawSettings($emojiFont, $strikeSize);
            $temp->annotateImage($draw, (int) round($strikeSize * 0.2), (int) round($strikeSize * 1.2), 0, $emoji);
            $temp->trimImage(0);
            $temp->setImagePage(0, 0, 0, 0);

            $trimmedWidth = $temp->getImageWidth();
            $trimmedHeight = $temp->getImageHeight();
            if ($trimmedWidth <= 0 || $trimmedHeight <= 0) {
                return 0.0;
            }

            $targetHeight = max(1, (int) round($fontSize * 0.95));
            $temp->resizeImage(0, $targetHeight, Imagick::FILTER_LANCZOS, 1);
            $renderedWidth = (float) $temp->getImageWidth();
            $topY = (int) round($baselineY - ($fontSize * 0.8));

            $canvas->compositeImage($temp, Imagick::COMPOSITE_OVER, $x, $topY);

            return max((float) $fontSize, $renderedWidth + ($fontSize * 0.12));
        } catch (Throwable) {
            return 0.0;
        } finally {
            $temp->clear();
            $temp->destroy();
        }
    }

    private function resolveEmojiStrikeSize(string $emojiFont, int $preferredSize): ?int
    {
        if (isset(self::$emojiStrikeCache[$emojiFont])) {
            return self::$emojiStrikeCache[$emojiFont];
        }

        $probe = new Imagick;
        $probe->newImage(250, 250, new ImagickPixel('transparent'), 'png');

        try {
            foreach (array_unique([$preferredSize, 64, 48, 109, 96, 40, 128, 32, 160]) as $candidateSize) {
                if ($candidateSize <= 0) {
                    continue;
                }
                try {
                    $draw = $this->drawSettings($emojiFont, $candidateSize);
                    $probe->annotateImage($draw, 20, 160, 0, '😀');
                    self::$emojiStrikeCache[$emojiFont] = $candidateSize;

                    return $candidateSize;
                } catch (Throwable) {
                    continue;
                }
            }
        } finally {
            $probe->clear();
            $probe->destroy();
        }

        return null;
    }

    private function drawSettings(string $font, int $fontSize): ImagickDraw
    {
        $draw = new ImagickDraw;
        $draw->setFont($font);
        $draw->setFontSize($fontSize);
        $draw->setTextAntialias(true);
        $draw->setTextEncoding('UTF-8');

        return $draw;
    }

    /** @return array<int, string> */
    private function wrap(
        Imagick $image,
        ImagickDraw $draw,
        ?ImagickDraw $emojiDraw,
        string $text,
        int $maximumWidth,
        int $fontSize,
    ): array {
        $lines = [];
        $paragraphs = preg_split('/\R/u', $text) ?: [''];

        foreach ($paragraphs as $paragraph) {
            $trimmedParagraph = trim($paragraph);
            if ($trimmedParagraph === '') {
                $lines[] = '';

                continue;
            }

            $words = preg_split('/\s+/u', $trimmedParagraph, -1, PREG_SPLIT_NO_EMPTY) ?: [''];
            $line = '';

            foreach ($words as $word) {
                $candidate = $line === '' ? $word : $line.' '.$word;
                if ($line !== '' && $this->measureStringWidth($image, $draw, $emojiDraw, $candidate, $fontSize) > $maximumWidth) {
                    $lines[] = $line;
                    $line = '';
                }

                if ($this->measureStringWidth($image, $draw, $emojiDraw, $word, $fontSize) > $maximumWidth) {
                    preg_match_all('/\X/u', $word, $matches);
                    $graphemes = $matches[0] !== [] ? $matches[0] : [$word];
                    foreach ($graphemes as $grapheme) {
                        $candidate = $line.$grapheme;
                        if ($line !== '' && $this->measureStringWidth($image, $draw, $emojiDraw, $candidate, $fontSize) > $maximumWidth) {
                            $lines[] = $line;
                            $line = '';
                        }
                        $line .= $grapheme;
                    }

                    continue;
                }

                $line = $line === '' ? $word : $line.' '.$word;
            }

            $lines[] = $line;
        }

        return $lines ?: [''];
    }

    private function measureStringWidth(
        Imagick $image,
        ImagickDraw $draw,
        ?ImagickDraw $emojiDraw,
        string $text,
        int $fontSize,
    ): float {
        $width = 0.0;

        foreach ($this->segmentRuns($text) as $segment) {
            if ($segment['is_emoji']) {
                if ($emojiDraw !== null) {
                    $emojiWidth = $this->safeTextWidth($image, $emojiDraw, $segment['text']);
                    $width += $emojiWidth > 0.0 ? $emojiWidth : (float) $fontSize * 1.1;
                } else {
                    $width += max((float) $fontSize * 1.1, $this->safeTextWidth($image, $draw, $segment['text']));
                }
            } else {
                $width += $this->safeTextWidth($image, $draw, $segment['text']);
            }
        }

        return $width;
    }

    private function safeTextWidth(Imagick $image, ImagickDraw $draw, string $text): float
    {
        try {
            return (float) ($image->queryFontMetrics($draw, $text)['textWidth'] ?? 0.0);
        } catch (Throwable) {
            return 0.0;
        }
    }

    /**
     * Split a string into contiguous plain-text runs and individual emoji grapheme clusters.
     *
     * @return list<array{text: string, is_emoji: bool}>
     */
    private function segmentRuns(string $text): array
    {
        if (preg_match_all('/\X/u', $text, $matches) === false || $matches[0] === []) {
            return [['text' => $text, 'is_emoji' => false]];
        }

        $runs = [];
        $textBuffer = '';

        foreach ($matches[0] as $grapheme) {
            if ($this->isEmojiCluster($grapheme)) {
                if ($textBuffer !== '') {
                    $runs[] = ['text' => $textBuffer, 'is_emoji' => false];
                    $textBuffer = '';
                }
                $runs[] = ['text' => $grapheme, 'is_emoji' => true];
            } else {
                $textBuffer .= $grapheme;
            }
        }

        if ($textBuffer !== '') {
            $runs[] = ['text' => $textBuffer, 'is_emoji' => false];
        }

        return $runs;
    }

    private function isEmojiCluster(string $grapheme): bool
    {
        if (preg_match(self::EMOJI_PATTERN, $grapheme) !== 1) {
            return false;
        }

        // Ignore plain ASCII symbols such as * or # unless combined with variation/keycap/ZWJ.
        if (strlen($grapheme) === 1 && ord($grapheme) < 128) {
            return false;
        }

        return true;
    }

    /** @return list<string> */
    private static function splitLongLine(string $line, int $maxLength): array
    {
        $units = preg_split('/(?<=[.!?])\s+/u', trim($line), -1, PREG_SPLIT_NO_EMPTY) ?: [trim($line)];
        $chunks = [];
        $current = '';

        foreach ($units as $unit) {
            if (mb_strlen($unit, 'UTF-8') > $maxLength) {
                if ($current !== '') {
                    $chunks[] = $current;
                    $current = '';
                }

                $words = preg_split('/\s+/u', $unit, -1, PREG_SPLIT_NO_EMPTY) ?: [$unit];
                $wordChunk = '';
                foreach ($words as $word) {
                    if ($wordChunk !== '' && mb_strlen($wordChunk.' '.$word, 'UTF-8') > $maxLength) {
                        $chunks[] = $wordChunk;
                        $wordChunk = '';
                    }
                    if (mb_strlen($word, 'UTF-8') > $maxLength) {
                        preg_match_all('/\X/u', $word, $m);
                        foreach ($m[0] as $grapheme) {
                            if ($wordChunk !== '' && mb_strlen($wordChunk.$grapheme, 'UTF-8') > $maxLength) {
                                $chunks[] = $wordChunk;
                                $wordChunk = '';
                            }
                            $wordChunk .= $grapheme;
                        }
                    } else {
                        $wordChunk = $wordChunk === '' ? $word : $wordChunk.' '.$word;
                    }
                }
                if ($wordChunk !== '') {
                    $chunks[] = $wordChunk;
                }

                continue;
            }

            if ($current !== '' && mb_strlen($current.' '.$unit, 'UTF-8') > $maxLength) {
                $chunks[] = $current;
                $current = '';
            }
            $current = $current === '' ? $unit : $current.' '.$unit;
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks ?: [''];
    }
}
