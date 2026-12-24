<?php

namespace App\Printing;

/**
 * ESC/POS bytes for a thermal printer (Food group P2). Only the commands
 * every 58mm/80mm receipt printer understands: reset, alignment, bold,
 * double size, feed and cut; plus a QR code and a raster picture for a
 * bill reported to a tax authority, which most current printers print. Text is printed as plain ASCII: a character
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

    /**
     * A QR code printed by the printer itself (GS ( k, model 2, error
     * correction M). Printers without QR support skip it, so the text it
     * holds should also be printed as a line.
     */
    public function qr(string $data, int $moduleSize = 6): self
    {
        $data = self::ascii($data);
        $length = strlen($data) + 3;
        $this->bytes .= "\x1D\x28\x6B\x04\x00\x31\x41\x32\x00"
            ."\x1D\x28\x6B\x03\x00\x31\x43".chr(max(1, min(16, $moduleSize)))
            ."\x1D\x28\x6B\x03\x00\x31\x45\x31"
            ."\x1D\x28\x6B".chr($length % 256).chr(intdiv($length, 256))."\x31\x50\x30".$data
            ."\x1D\x28\x6B\x03\x00\x31\x51\x30";

        return $this;
    }

    /** A picture (a JPEG or PNG file) as a black-and-white raster (GS v 0), $width dots wide. */
    public function image(string $path, int $width = 192): self
    {
        $source = @imagecreatefromstring((string) @file_get_contents($path));

        if ($source === false) {
            return $this;
        }

        $width = intdiv(max(8, $width), 8) * 8;
        $height = max(1, (int) round(imagesy($source) * $width / imagesx($source)));
        $image = imagescale($source, $width, $height);
        $bytesPerRow = intdiv($width, 8);
        $raster = '';

        for ($y = 0; $y < $height; $y++) {
            for ($byte = 0; $byte < $bytesPerRow; $byte++) {
                $bits = 0;

                for ($bit = 0; $bit < 8; $bit++) {
                    $rgb = imagecolorat($image, $byte * 8 + $bit, $y);
                    $luma = 0.299 * (($rgb >> 16) & 0xFF) + 0.587 * (($rgb >> 8) & 0xFF) + 0.114 * ($rgb & 0xFF);
                    $bits |= ($luma < 128 ? 1 : 0) << (7 - $bit);
                }

                $raster .= chr($bits);
            }
        }

        $this->bytes .= "\x1D\x76\x30\x00".chr($bytesPerRow % 256).chr(intdiv($bytesPerRow, 256)).chr($height % 256).chr(intdiv($height, 256)).$raster;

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
