<?php

namespace App\Services;

use App\Actions\StudentCheckIns;
use App\Actions\Students;
use App\Models\Customer;
use App\Models\Shop;
use App\Models\Student;
use App\Services\Marketing\QrCodeService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Student ID cards (Education group P2): card-sized, the member card's
 * pattern. Photo, name, class, admission number, the school's phone and the
 * QR the gate scans (StudentCheckIns). The parent's phone and the home
 * address appear only if the school chooses (shops.id_card_show_*, or the
 * student's own choice when set): a card the school hands out, to help
 * return a lost child, never a link anyone can forward.
 */
class StudentCardPdfService
{
    public const MAX_PER_FILE = 200;

    public function __construct(private readonly QrCodeService $qr) {}

    public function download(Student $student): StreamedResponse
    {
        $output = $this->render(collect([$student]));

        return response()->streamDownload(fn () => print ($output), 'id-card-'.$student->admission_no.'.pdf');
    }

    /** @param  Collection<int, Student>  $students */
    public function downloadMany(Collection $students, string $name): StreamedResponse
    {
        $output = $this->render($students);

        return response()->streamDownload(fn () => print ($output), $name.'.pdf');
    }

    /** @param  Collection<int, Student>  $students */
    public function render(Collection $students): string
    {
        $students = $students->take(self::MAX_PER_FILE);
        $shop = Shop::findOrFail($students->first()->shop_id);

        return Pdf::loadView('pdf.student-card', [
            'shop' => $shop,
            'cards' => $students->map(fn (Student $student) => $this->card($student, $shop))->values()->all(),
        ])->setPaper([0, 0, 243, 153])->output();
    }

    /** @return array<string, mixed> */
    protected function card(Student $student, Shop $shop): array
    {
        $student->loadMissing(['section' => fn ($q) => $q->withoutGlobalScopes()->with(['schoolClass' => fn ($c) => $c->withoutGlobalScopes()])]);
        $family = Customer::withoutGlobalScopes()->find($student->customer_id);
        $showPhone = $student->card_show_phone ?? (bool) $shop->id_card_show_phone;
        $showAddress = $student->card_show_address ?? (bool) $shop->id_card_show_address;
        $photo = null;

        if ($student->photo_path !== null && Storage::disk(Students::PHOTO_DISK)->exists($student->photo_path)) {
            $photo = 'data:'.(Storage::disk(Students::PHOTO_DISK)->mimeType($student->photo_path) ?: 'image/jpeg').';base64,'.base64_encode(Storage::disk(Students::PHOTO_DISK)->get($student->photo_path));
        }

        return [
            'name' => $student->name,
            'class' => $student->classLabel(),
            'admission_no' => $student->admission_no,
            'photo' => $photo,
            'parent_phone' => $showPhone ? $family?->phone : null,
            'address' => $showAddress ? $student->home_address : null,
            'qr' => $this->qr->dataUri(StudentCheckIns::code($student), 5),
        ];
    }
}
