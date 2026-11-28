<?php

namespace App\Http\Controllers;

use App\Models\Registration;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RegistrationBrowseController extends Controller
{
    public function home(): Response
    {
        return response()->view('admin.home')->header('Cache-Control', 'private, no-store');
    }

    public function index(): Response
    {
        return response()->view('admin.registrations.index', [
            'registrations' => Registration::forOfficerReview()->paginate(25),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function export(): StreamedResponse
    {
        return response()->streamDownload(function (): void {
            $file = fopen('php://output', 'wb');

            try {
                fputcsv($file, [
                    'Accepted at (UTC)', 'First name', 'Last name', 'Email', 'Newsletter requested',
                    'Where did you hear about us?', 'Referral Other detail', 'What led you here?',
                    'Source Other detail', 'Comments',
                ], escape: '', eol: "\r\n");

                foreach (Registration::forOfficerReview()->cursor() as $registration) {
                    fputcsv($file, [
                        $registration->accepted_at->utc()->format('Y-m-d H:i:s.u'),
                        $this->spreadsheetText($registration->first_name),
                        $this->spreadsheetText($registration->last_name),
                        $this->spreadsheetText($registration->email),
                        $registration->newsletter ? 'Yes' : 'No',
                        $registration->referral_other ? 'Other' : $this->spreadsheetText($registration->referral_event_name),
                        $this->spreadsheetText($registration->referral_other_detail),
                        $this->spreadsheetText($registration->sourceLabel()),
                        $this->spreadsheetText($registration->source_other_detail),
                        $this->spreadsheetText($registration->comments),
                    ], escape: '', eol: "\r\n");
                }
            } finally {
                fclose($file);
            }
        }, 'registrations.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Quoting separates CSV cells. A leading apostrophe also stops spreadsheets evaluating formula-like cells. */
    private function spreadsheetText(?string $value): string
    {
        $value ??= '';

        return preg_match('/^(?:[\t\r\n]|[\p{Z}\p{Cc}\p{Cf}]*[=+\-@＝＋－＠])/u', $value) === 1 ? "'".$value : $value;
    }
}
