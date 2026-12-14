<?php

namespace App\Http\Controllers;

use App\Actions\PruneRecords;
use App\Models\Event;
use App\Models\RegistrationResponse;
use App\Support\Csv;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class RecordPruningController extends Controller
{
    public function select(?Event $event = null): Response
    {
        return response()->view('admin.retention.review', $this->page($event))
            ->header('Cache-Control', 'private, no-store');
    }

    public function preview(Request $request, PruneRecords $prune, ?Event $event = null): Response
    {
        $ids = $this->ids($request, $event);
        $review = $prune->review($request->user(), $ids, $event?->id);

        return response()->view('admin.retention.review', $this->page($event) + ['review' => $review, 'ids' => $ids])
            ->header('Cache-Control', 'private, no-store');
    }

    public function download(Request $request, PruneRecords $prune, ?Event $event = null): Response
    {
        $review = $prune->review($request->user(), $this->ids($request, $event), $event?->id);
        $digest = $this->requireSameReview($request, $review);
        $file = fopen('php://temp', 'w+b');
        try {
            fputcsv($file, ['Record group', 'Record ID', 'Details'], escape: '', eol: "\r\n");
            foreach ($review['rows'] as $group => $rows) {
                foreach ($rows as $row) {
                    $details = $row instanceof RegistrationResponse
                        ? $row->only(['registration_id', 'settled_at'])
                        : Arr::except($row->getAttributes(), ['id', 'email_key', 'fingerprint', 'queue_token', 'claim_token', 'submission_attempt_id', 'correlation_id']);
                    fputcsv($file, [$group, $row->id, Csv::spreadsheetText(json_encode($details, JSON_THROW_ON_ERROR))], escape: '', eol: "\r\n");
                }
            }
            foreach ($review['newsletterPlan'] as $plan) {
                fputcsv($file, ['Newsletter change', $plan['work_id'], json_encode($plan, JSON_THROW_ON_ERROR)], escape: '', eol: "\r\n");
            }
            rewind($file);
            $csv = stream_get_contents($file);
        } finally {
            fclose($file);
        }

        $request->session()->put($this->sessionKey($event), [$digest, now()->addMinutes(15)->timestamp]);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="retention-selection.csv"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function destroy(Request $request, PruneRecords $prune, ?Event $event = null): RedirectResponse
    {
        $ids = $this->ids($request, $event);
        $input = $request->validate(['review' => ['required', 'string', 'size:64'], 'confirm' => ['accepted']]);
        [$downloaded, $expires] = $request->session()->get($this->sessionKey($event), ['', 0]);
        if ($expires < now()->timestamp || ! hash_equals($downloaded, $input['review'])) {
            throw ValidationException::withMessages(['selection' => 'Review and download this exact selection before confirming.']);
        }

        $prune->confirm($request->user(), $ids, $event?->id, $downloaded);
        $request->session()->forget($this->sessionKey($event));

        return to_route($this->page($event)['routePrefix'].'.select', $event ? [$event] : [], 303)
            ->with('status', $event === null ? 'The reviewed records were removed.' : 'The giveaway is retired and the reviewed records were removed.');
    }

    private function ids(Request $request, ?Event $event): array
    {
        $input = $request->validate(['registration_ids' => [$event === null ? 'required' : 'nullable', 'string', 'max:6500']]);
        $value = $input['registration_ids'] ?? '';
        $list = $value === '' ? [] : preg_split('/\s*,\s*/', trim($value));
        $ids = [];
        foreach ($list as $id) {
            if (! ctype_digit($id) || (int) $id < 1 || (string) (int) $id !== $id) {
                throw ValidationException::withMessages(['registration_ids' => 'Enter positive registration IDs separated by commas.']);
            }
            $ids[] = (int) $id;
        }
        if (count($ids) > PruneRecords::MAX_REGISTRATIONS || count($ids) !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['registration_ids' => 'Use up to '.PruneRecords::MAX_REGISTRATIONS.' distinct registration IDs.']);
        }
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    private function requireSameReview(Request $request, array $review): string
    {
        $input = $request->validate(['review' => ['required', 'string', 'size:64']]);
        if (! hash_equals($review['digest'], $input['review'])) {
            throw ValidationException::withMessages(['selection' => 'The records changed. Review the selection again.']);
        }

        return $input['review'];
    }

    private function sessionKey(?Event $event): string
    {
        return 'retention_download.'.($event === null ? 'prune' : 'retire-'.$event->id);
    }

    private function page(?Event $event): array
    {
        return ['event' => $event, 'routePrefix' => $event === null ? 'admin.retention' : 'admin.retirement'];
    }
}
