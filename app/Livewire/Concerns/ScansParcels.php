<?php

namespace App\Livewire\Concerns;

use App\Actions\Consignments;
use Illuminate\Validation\ValidationException;

/** A scan box that takes one number or many, and lists what happened to each, newest first (Courier Network's hub screens). */
trait ScansParcels
{
    public string $scan = '';

    /** @var list<array{ok: bool, text: string}> */
    public array $scanned = [];

    /** @param  \Closure(string): string  $each  handles one number and says what happened; a refusal is a ValidationException */
    protected function scanEach(\Closure $each): void
    {
        $numbers = Consignments::numbers($this->scan);
        $this->scan = '';

        foreach ($numbers as $number) {
            try {
                $line = ['ok' => true, 'text' => $each($number)];
            } catch (ValidationException $e) {
                $line = ['ok' => false, 'text' => collect($e->errors())->flatten()->first()];
            }

            array_unshift($this->scanned, $line);
        }

        $this->scanned = array_slice($this->scanned, 0, max(20, count($numbers)));
    }
}
