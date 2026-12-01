<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\OrderInvoiceMail;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Notifications\NewOrderReceived;
use App\Notifications\OrderStatusUpdated;
use App\Notifications\RefundRequestSubmitted;
use App\Support\OrderInventory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class AdminOrderController extends Controller
{
    public function notifications(Request $request): JsonResponse
    {
        $admin = $request->user('admin');
        $unreadCount = $admin->unreadNotifications()
            ->whereIn('type', [NewOrderReceived::class, RefundRequestSubmitted::class])
            ->count();
        $notifications = $admin->notifications()
            ->whereIn('type', [NewOrderReceived::class, RefundRequestSubmitted::class])
            ->latest()
            ->limit(30)
            ->get();
        $processingOrderCount = Order::query()->where('status', 'processing')->count();
        $pendingRefundRequestCount = RefundRequest::query()->where('status', 'pending')->count();

        return response()->json([
            'unread_count' => $unreadCount,
            'processing_orders_count' => $processingOrderCount,
            'pending_refund_requests_count' => $pendingRefundRequestCount,
            'notifications' => $notifications->map(function ($notification) {
                $isRefundRequest = $notification->type === RefundRequestSubmitted::class;

                return [
                    'id' => $notification->id,
                    'kind' => $isRefundRequest ? 'refund_request' : 'order',
                    'order_number' => $notification->data['order_number'] ?? 'Order update',
                    'buyer' => $notification->data['buyer'] ?? 'Customer',
                    'total' => (float) ($notification->data['total'] ?? 0),
                    'items' => (int) ($notification->data['items'] ?? 0),
                    'message' => $notification->data['message'] ?? 'A new order was placed.',
                    'url' => $isRefundRequest
                        ? route('admin.refunds.show', ['refundRequest' => (int) ($notification->data['refund_request_id'] ?? 0)])
                        : route('admin.orders.show', ['order' => (int) ($notification->data['order_id'] ?? 0)]),
                    'read_at' => $notification->read_at?->toIso8601String(),
                    'created_at' => $notification->created_at?->toIso8601String(),
                ];
            })->values(),
        ])->header('Cache-Control', 'no-store');
    }

    public function markNotificationRead(Request $request, string $notification): JsonResponse
    {
        $admin = $request->user('admin');
        $admin->notifications()
            ->whereIn('type', [NewOrderReceived::class, RefundRequestSubmitted::class])
            ->whereKey($notification)
            ->firstOrFail()
            ->markAsRead();

        return response()->json([
            'unread_count' => $admin->unreadNotifications()
                ->whereIn('type', [NewOrderReceived::class, RefundRequestSubmitted::class])
                ->count(),
        ]);
    }

    public function markAllNotificationsRead(Request $request): JsonResponse
    {
        $admin = $request->user('admin');
        $admin->unreadNotifications()
            ->whereIn('type', [NewOrderReceived::class, RefundRequestSubmitted::class])
            ->update(['read_at' => now()]);

        return response()->json(['unread_count' => 0]);
    }

    public function index(Request $request): View
    {
        $statuses = ['processing', 'shipped', 'completed', 'cancelled'];
        $request->validate([
            'status' => ['nullable', Rule::in($statuses)],
        ]);

        $orders = Order::query()
            ->when($request->filled('q'), function ($query) use ($request) {
                $search = $request->string('q')->trim()->toString();
                $query->where(function ($query) use ($search) {
                    $query->where('customer_name', 'like', "%{$search}%")
                        ->orWhere('customer_email', 'like', "%{$search}%")
                        ->orWhere('id', 'like', "%{$search}%");
                });
            })
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')->toString()))
            ->withCount('items')
            ->latest()
            ->paginate(10)
            ->withQueryString();

        return view('admin.orders.index', compact('orders', 'statuses'));
    }

    public function show(Order $order): View
    {
        return view('admin.orders.show', [
            'order' => $order->load('items'),
            'nextStatuses' => match ($order->status) {
                'processing' => ['shipped', 'cancelled'],
                'shipped' => ['completed'],
                default => [],
            },
        ]);
    }

    public function updateStatus(Request $request, Order $order): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['processing', 'shipped', 'completed', 'cancelled'])],
        ]);

        $statusChanged = DB::transaction(function () use ($order, $data) {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            $previousStatus = $lockedOrder->status;
            if ($data['status'] === $previousStatus) {
                return false;
            }

            $allowedStatuses = match ($lockedOrder->status) {
                'processing' => ['shipped', 'cancelled'],
                'shipped' => ['completed'],
                default => [],
            };
            if (! in_array($data['status'], $allowedStatuses, true)) {
                throw ValidationException::withMessages([
                    'status' => ['Order status can only move forward. Completed or cancelled orders cannot be changed.'],
                ]);
            }

            if ($data['status'] === 'cancelled') {
                OrderInventory::restoreForCancellation($lockedOrder);
            }

            $lockedOrder->update($data);

            return $previousStatus !== $lockedOrder->status;
        });

        if ($statusChanged && $order->user) {
            $order->user->notify(new OrderStatusUpdated($order->fresh()));
        }

        return redirect()->route('admin.orders.show', $order)->with('status', 'Order status updated.');
    }

    public function exportSalesCsv(Request $request): StreamedResponse
    {
        $range = $request->query('range', 'day');

        abort_unless(in_array($range, ['day', 'month', 'year'], true), 400, 'Invalid sales range.');

        $query = Order::query()
            ->where('status', '!=', 'cancelled')
            ->with('items');

        if ($range === 'day') {
            $query->whereDate('created_at', today());
        } elseif ($range === 'month') {
            $query->whereMonth('created_at', now()->month)
                ->whereYear('created_at', now()->year);
        } else {
            $query->whereYear('created_at', now()->year);
        }

        $orders = $query->orderBy('created_at')->get();

        $filename = sprintf('sales_%s_%s.csv', $range, now()->format('Ymd'));

        $salesTotal = (float) $orders->sum(fn (Order $order) => (float) $order->total);

        return response()->streamDownload(function () use ($orders, $salesTotal) {
            $handle = fopen('php://output', 'w');

            fputcsv($handle, [
                'Order Number',
                'Customer Name',
                'Customer Email',
                'Status',
                'Order Total',
                'Product',
                'Brand',
                'Variant',
                'Quantity',
                'Unit Price',
                'Line Total',
                'Created At',
            ]);

            foreach ($orders as $order) {
                if ($order->items->isEmpty()) {
                    fputcsv($handle, [
                        $order->order_number,
                        $order->customer_name,
                        $order->customer_email,
                        ucfirst($order->status),
                        number_format((float) $order->total, 2, '.', ''),
                        '',
                        '',
                        '',
                        '',
                        '',
                        '',
                        $order->created_at->format('Y-m-d H:i:s'),
                    ]);
                } else {
                    foreach ($order->items as $item) {
                        fputcsv($handle, [
                            $order->order_number,
                            $order->customer_name,
                            $order->customer_email,
                            ucfirst($order->status),
                            number_format((float) $order->total, 2, '.', ''),
                            $item->product_name,
                            $item->brand,
                            $item->color,
                            $item->quantity,
                            number_format((float) $item->unit_price, 2, '.', ''),
                            number_format((float) $item->quantity * (float) $item->unit_price, 2, '.', ''),
                            $order->created_at->format('Y-m-d H:i:s'),
                        ]);
                    }
                }
            }

            fputcsv($handle, [
                'Range Total Sales',
                '',
                '',
                '',
                number_format($salesTotal, 2, '.', ''),
                '',
                '',
                '',
                '',
                '',
                '',
                '',
            ]);

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=utf-8']);
    }

    public function printInvoice(Order $order): View
    {
        return view('admin.orders.invoice', ['order' => $order->load('items')]);
    }

    public function emailInvoice(Order $order): RedirectResponse
    {
        if (in_array(config('mail.default'), ['log', 'array'], true)) {
            return back()->withErrors([
                'invoice' => 'Email delivery is not configured on this server. Configure SMTP in the hosting environment and try again.',
            ]);
        }

        try {
            Mail::to($order->customer_email)->send(new OrderInvoiceMail($order->load('items')));
        } catch (TransportExceptionInterface $exception) {
            Log::error('Order invoice email delivery failed.', [
                'order_id' => $order->id,
                'exception' => $exception::class,
            ]);

            return back()->withErrors([
                'invoice' => 'The invoice could not be emailed. Check the mail settings and try again.',
            ]);
        }

        return redirect()->route('admin.orders.show', $order)->with('status', 'Invoice emailed to the customer.');
    }
}
