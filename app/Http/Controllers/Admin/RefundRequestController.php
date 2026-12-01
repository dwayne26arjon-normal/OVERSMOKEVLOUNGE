<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\RefundEvidence;
use App\Models\RefundRequest;
use App\Notifications\RefundRequestReviewed;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RefundRequestController extends Controller
{
    private const STATUSES = ['pending', 'approved', 'rejected', 'refunded'];

    public function index(Request $request): View
    {
        $request->validate([
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $requests = RefundRequest::query()
            ->with(['order', 'customer'])
            ->when($request->filled('q'), function ($query) use ($request): void {
                $search = $request->string('q')->trim()->toString();
                $orderNumberId = preg_match('/^OS-0*([0-9]+)$/i', $search, $matches) === 1
                    ? $matches[1]
                    : null;

                $query->where(function ($query) use ($search, $orderNumberId): void {
                    $query->whereHas('order', function ($query) use ($search, $orderNumberId): void {
                        $query->where('id', 'like', "%{$search}%");
                        if ($orderNumberId !== null) {
                            $query->orWhere('id', $orderNumberId);
                        }
                    })
                        ->orWhereHas('customer', fn ($query) => $query->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%"));
                });
            })
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')->toString()))
            ->when($request->filled('date'), fn ($query) => $query->whereDate('created_at', $request->string('date')->toString()))
            ->orderByRaw("CASE status WHEN 'pending' THEN 0 WHEN 'approved' THEN 1 WHEN 'rejected' THEN 2 ELSE 3 END")
            ->latest()
            ->paginate(10)
            ->withQueryString();

        $counts = RefundRequest::query()
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        return view('admin.refunds.index', [
            'requests' => $requests,
            'statuses' => self::STATUSES,
            'counts' => $counts,
        ]);
    }

    public function show(RefundRequest $refundRequest): View
    {
        return view('admin.refunds.show', [
            'refundRequest' => $refundRequest->load(['order.items', 'customer', 'reviewer', 'evidences']),
        ]);
    }

    public function update(Request $request, RefundRequest $refundRequest): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['approved', 'rejected', 'refunded'])],
            'approved_amount' => [
                'required_if:status,approved',
                'nullable',
                'numeric',
                'decimal:0,2',
                'min:0.01',
                'max:'.$refundRequest->order->total,
            ],
            'admin_note' => ['required_if:status,rejected', 'nullable', 'string', 'max:2000'],
            'refund_method' => ['required_if:status,refunded', 'nullable', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($request, $refundRequest, $data): void {
            $lockedRequest = RefundRequest::query()
                ->lockForUpdate()
                ->findOrFail($refundRequest->id);

            if ($lockedRequest->status === 'pending' && in_array($data['status'], ['approved', 'rejected'], true)) {
                $lockedRequest->update([
                    'status' => $data['status'],
                    'approved_amount' => $data['status'] === 'approved' ? $data['approved_amount'] : null,
                    'admin_note' => $data['admin_note'] ?? null,
                    'reviewed_by' => $request->user('admin')->id,
                    'reviewed_at' => now(),
                ]);
                $lockedRequest->customer->notify(new RefundRequestReviewed($lockedRequest));

                return;
            }

            if ($lockedRequest->status === 'approved' && $data['status'] === 'refunded') {
                $lockedRequest->update([
                    'status' => 'refunded',
                    'refund_method' => $data['refund_method'],
                    'completed_by' => $request->user('admin')->id,
                    'completed_at' => now(),
                ]);

                return;
            }

            throw ValidationException::withMessages([
                'status' => ['This refund request has already been reviewed or cannot be moved to that status.'],
            ]);
        });

        $statusMessage = match ($data['status']) {
            'approved' => 'Refund request approved. The customer can view the decision in their order history.',
            'rejected' => 'Refund request declined.',
            'refunded' => 'Refund marked as manually completed.',
        };

        return redirect()
            ->route('admin.refunds.show', $refundRequest)
            ->with('status', $statusMessage);
    }

    public function downloadEvidence(RefundEvidence $evidence)
    {
        $extension = pathinfo($evidence->path, PATHINFO_EXTENSION);

        return Storage::disk($evidence->disk)->download(
            $evidence->path,
            'refund-evidence-'.$evidence->id.($extension !== '' ? '.'.$extension : ''),
            [
                'Content-Type' => $evidence->mime_type,
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    public function previewEvidence(RefundEvidence $evidence)
    {
        abort_unless(in_array($evidence->mime_type, [
            'image/jpeg',
            'image/png',
            'image/webp',
            'video/mp4',
            'video/quicktime',
            'video/webm',
        ], true), 404);
        abort_unless($evidence->disk === 'local', 404);

        $disk = Storage::disk('local');
        abort_unless($disk->exists($evidence->path), 404);

        $response = response()->file($disk->path($evidence->path), [
            'Content-Type' => $evidence->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
