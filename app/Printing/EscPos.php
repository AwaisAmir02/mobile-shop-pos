<?php

namespace App\Printing;

/**
 * ESC/POS bytes for a thermal printer (Food group P2). Only the commands
 * every 58mm/80mm receipt printer understands: reset, alignment, bold,
 * double size, feed and cut. Text is printed as plain ASCII: a character
 * the printer's code page can't show (Urdu script, curly quotes) becomes a
 * close ASCII one or "?".
 */
final class EscPos
{
    private string $bytes = "\x1B\x40";

    public function __construct(private readonly int $columns = 48) {}

    public function columns(): int
    {
        return $this->columns;
    }

    public function center(): self
    {
        $this->bytes .= "\x1B\x61\x01";

        return $this;
    }

    public function left(): self
    {
        $this->bytes .= "\x1B\x61\x00";

        return $this;
    }

    public function bold(bool $on = true): self
    {
        $this->bytes .= "\x1B\x45".($on ? "\x01" : "\x00");

        return $this;
    }

    /** Double width and height: half as many characters fit on a line. */
    public function large(bool $on = true): self
    {
        $this->bytes .= "\x1D\x21".($on ? "\x11" : "\x00");

        return $this;
    }

    public function line(string $text = ''): self
    {
        $this->bytes .= self::ascii($text)."\n";

        return $this;
    }

    /** Wraps long text to the paper's width. */
    public function wrapped(string $text, int $columns = 0): self
    {
        foreach (explode("\n", wordwrap(self::ascii($text), $columns ?: $this->columns, "\n", true)) as $part) {
            $this->bytes .= $part."\n";
        }

        return $this;
    }

    /** Text on the left, an amount on the right, on one line. */
    public function pair(string $left, string $right): self
    {
        $left = self::ascii($left);
        $right = self::ascii($right);
        $room = max(1, $this->columns - strlen($right) - 1);

        if (strlen($left) > $room) {
            $this->wrapped($left);

            return $this->line(str_pad($right, $this->columns, ' ', STR_PAD_LEFT));
        }

        return $this->line(str_pad($left, $room).' '.$right);
    }

    public function rule(): self
    {
        return $this->line(str_repeat('-', $this->columns));
    }

    public function feed(int $lines = 1): self
    {
        $this->bytes .= "\x1B\x64".chr(max(0, min(255, $lines)));

        return $this;
    }

    /** Feeds clear of the cutter and cuts. */
    public function cut(): self
    {
        $this->bytes .= "\x1D\x56\x42\x03";

        return $this;
    }

    public function bytes(): string
    {
        return $this->bytes;
    }

    public static function ascii(string $text): string
    {
        $text = strtr($text, ['’' => "'", '‘' => "'", '“' => '"', '”' => '"', '–' => '-', '—' => '-', '×' => 'x', '·' => '-', '…' => '...', 'é' => 'e', 'Rs ' => 'Rs ']);
        $out = '';

        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            $code = mb_ord($char);
            $out .= $code >= 32 && $code < 127 ? $char : ($char === "\n" ? "\n" : '?');
        }

        return $out;
    }
}
