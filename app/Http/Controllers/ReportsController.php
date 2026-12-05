<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Destination;
use App\Models\Drivers;
use App\Models\OperatingOrder;
use App\Models\ShareLink;
use App\Models\ShipOrderData;
use App\Models\ShippingLine;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Reports\ClientAccountStatement;
use App\Services\Reports\VehicleStatement;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReportsController extends Controller
{
    /** Report types that can be shared publicly, with the body fields each one accepts. */
    private const SHAREABLE_REPORTS = [
        'vehicle_report' => ['number'],
        'torrents_report' => ['number'],
        'loading_withdrawal_report' => ['number'],
        'client_account_statements' => ['number', 'name', 'clientName', 'client_id'],
        'vehicle_statement' => ['is_cleared', 'from_date', 'to_date', 'vehicle_number', 'vehicle_type', 'office_name', 'search'],
    ];

    /** How long a newly created share link stays valid. */
    private const SHARE_LINK_DAYS = 30;

    /**
     * The user whose access limits apply to a report: the logged-in user, or the
     * creator of a public share link while it is being served.
     */
    private ?User $viewer = null;

    private function viewer(): ?User
    {
        return $this->viewer ?? auth()->user();
    }

    /**
     * Match ship orders by permit number (رقم الإذن), booking number (رقم البوكنج)
     * or inbound bill of lading number (بوليصة الوارد).
     */
    private function shipOrdersMatching(string $searchValue)
    {
        $searchValue = trim($searchValue);

        return ShipOrderData::query()->visibleTo($this->viewer())->where(function ($q) use ($searchValue) {
            $q->where('order_number', 'LIKE', "%{$searchValue}%")
                ->orWhereHas('shipBookings', fn ($b) => $b->where('booking_number', 'LIKE', "%{$searchValue}%"))
                ->orWhereHas('shipPolicies', fn ($p) => $p->where('policy_number', 'LIKE', "%{$searchValue}%"));
        });
    }

    public function vehicleReport($number)
    {
        try {
            $searchValue = $number;

            // Check if ship order exists
            $shipOrder = $this->shipOrdersMatching($searchValue)->first();
            if (! $shipOrder) {
                return response()->json(['error' => 'Ship order not found'], 404);
            }

            $report = $this->shipOrdersMatching($searchValue)
                ->with('operatingOrder')
                ->with('operatingOrder.vehicles.vehicle')
                ->with('operatingOrder.drivers.driver')
                ->with('policies.vehicleDriverAssignments.vehicle')
                ->with('policies.vehicleDriverAssignments.driver')
                ->with('policies.vehicleDriverAssignments.shipContainers.torrentContainers')
                ->with('shipLineClients.client')
                ->with('shipLineClients.shipLineClientFactories.factory')
                ->get();

            return response()->json(
                [
                    'ship_orders_data' => $report,
                    'ship_order_type' => $shipOrder->getShipOrderType(),
                ],
                200
            );
        } catch (\Throwable $th) {
            return response()->json(['error' => $this->safeError($th)], 500);
        }
    }

    public function torrentsReports($number)
    {
        try {
            $searchValue = $number;
            // Check if ship order exists
            $shipOrder = $this->shipOrdersMatching($searchValue)->first();
            if (! $shipOrder) {
                return response()->json(['error' => 'Ship order not found'], 404);
            }

            $report = $this->shipOrdersMatching($searchValue)
                ->with('policies.vehicleDriverAssignments.shipContainers.torrentContainers')
                ->with('operatingOrder')
                ->with('operatingOrder.torrentContainers.container')
                ->with('shipLineClients.client')
                ->with('shipLineClients.shipLineClientFactories.factory')
                ->get();

            return response()->json(
                [
                    'ship_orders_data' => $report,
                    'ship_order_type' => $shipOrder->getShipOrderType(),
                ],
                200
            );
        } catch (\Throwable $th) {
            return response()->json(['error' => $this->safeError($th)], 500);
        }
    }

    public function LoadingWithdrawalReport($number)
    {
        try {
            $searchValue = $number;

            // Check if ship order exists
            $shipOrder = ShipOrderData::visibleTo($this->viewer())->where('order_number', 'LIKE', "%{$searchValue}%")->first();
            if (! $shipOrder) {
                return response()->json(['error' => 'Ship order not found'], 404);
            }

            $report = ShipOrderData::query()
                ->visibleTo($this->viewer())
                ->where('order_number', 'LIKE', "%{$searchValue}%")
                ->with('operatingOrder.vehicles.vehicle')
                ->with('operatingOrder.drivers.driver')
                ->with('operatingOrder.torrentContainers')
                ->with('operatingOrder.torrentContainers.container')
                ->with('shipLineClients.shipLineClientFactories.factory')
                ->with('shipLineClients.client')
                ->get();

            return response()->json(
                [
                    'ship_orders_data' => $report,
                    'ship_order_type' => $shipOrder->getShipOrderType(),
                ],
                200
            );
        } catch (\Throwable $th) {
            return response()->json(['error' => $this->safeError($th)], 500);
        }
    }

    public function clientAccountStatements(Request $request)
    {
        try {
            $data = (new ClientAccountStatement)->build($request, $this->viewer());
            if ($data === null) {
                return response()->json([
                    'error' => 'No ship orders found for the given order number and client name',
                ], 404);
            }

            return response()->json(['success' => true, 'data' => $data], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'error' => 'Failed to generate client account statements',
                'message' => $this->safeError($th),
            ] + (config('app.debug') ? ['line' => $th->getLine(), 'file' => $th->getFile()] : []), 500);
        }
    }

    public function vehicleStatement(Request $request)
    {
        try {
            ['page' => $page, 'body' => $body] = (new VehicleStatement)->build($request, $this->viewer());

            return response()->json($body, 200)
                ->header('X-Current-Page', $page->currentPage())
                ->header('X-Last-Page', $page->lastPage())
                ->header('X-Per-Page', $page->perPage())
                ->header('X-Total-Count', $page->total());
        } catch (\Throwable $th) {
            // safeError logs unexpected errors and rethrows validation/HTTP ones.
            return response()->json([
                'error' => 'Failed to generate vehicle statement',
                'message' => $this->safeError($th),
            ], 500);
        }
    }

    public function GenerateShareLink(Request $request)
    {
        $validated = $request->validate([
            'type' => ['required', 'string', Rule::in(array_keys(self::SHAREABLE_REPORTS))],
            'body' => 'required|array',
        ]);

        // Keep only the fields the report understands, as plain scalars.
        $body = collect($validated['body'])
            ->only(self::SHAREABLE_REPORTS[$validated['type']])
            ->filter(fn ($value) => is_scalar($value) && trim((string) $value) !== '')
            ->map(fn ($value) => is_string($value) ? trim($value) : $value)
            ->all();

        // A link must point at something specific; an empty search would share every order.
        $needsTarget = $validated['type'] !== 'vehicle_statement';
        if ($needsTarget && empty($body['number']) && empty($body['name']) && empty($body['clientName']) && empty($body['client_id'])) {
            throw ValidationException::withMessages(['body' => 'حدد رقم الإذن أو العميل قبل مشاركة التقرير.']);
        }

        // Single-order reports are pinned to exactly one order the sender can see, so a
        // partial search (e.g. "0002") can never share several orders at once.
        if (in_array($validated['type'], ['vehicle_report', 'torrents_report', 'loading_withdrawal_report'], true)) {
            $number = (string) ($body['number'] ?? '');
            $matches = $validated['type'] === 'loading_withdrawal_report'
                ? ShipOrderData::visibleTo($request->user())->where('order_number', 'LIKE', "%{$number}%")
                : $this->shipOrdersMatching($number);
            $orderNumbers = $matches->limit(2)->pluck('order_number');
            if ($orderNumbers->count() !== 1) {
                throw ValidationException::withMessages(['body' => $orderNumbers->isEmpty()
                    ? 'لا يوجد أمر مطابق لهذا الرقم.'
                    : 'هذا الرقم يطابق أكثر من أمر. أدخل رقم الإذن أو البوكنج أو البوليصة كاملاً.']);
            }
            $body['number'] = $orderNumbers->first();
        }

        $link = ShareLink::create([
            'serial_number' => ShareLink::generateSerialNumber(),
            'user_id' => $request->user()->id,
            'type' => $validated['type'],
            'body' => $body,
            'expires_at' => now()->addDays(self::SHARE_LINK_DAYS),
        ]);

        return response()->json([
            'serial' => $link->serial_number,
            'url' => rtrim(config('app.frontend_url'), '/').'/reports/share-links/'.$link->serial_number,
            'expires_at' => $link->expires_at,
        ]);
    }

    public function getSharedReport(Request $request, $serial)
    {
        $link = ShareLink::with('user')->where('serial_number', $serial)->first();
        if (! $link || $link->isExpired() || ! $link->user) {
            // Expired links and links whose creator was removed are treated as not found.
            return response()->json([
                'error' => 'Share link not found',
                'message' => 'الرابط غير موجود أو انتهت صلاحيته.',
            ], 404);
        }

        // The report is served with the access limits of the user who created the link.
        $this->viewer = $link->user;
        $request->setUserResolver(fn () => $link->user);

        $body = $link->payload();
        $request->replace($body);
        $number = trim((string) ($body['number'] ?? ''));

        try {
            $report = match ($link->type) {
                'vehicle_report' => $this->vehicleReport($number),
                'torrents_report' => $this->torrentsReports($number),
                'loading_withdrawal_report' => $this->LoadingWithdrawalReport($number),
                'client_account_statements' => $this->clientAccountStatements($request),
                'vehicle_statement' => $this->vehicleStatement($request),
                default => null,
            };
        } finally {
            $this->viewer = null;
        }

        if (! $report) {
            return response()->json(['error' => 'Invalid report type'], 400);
        }
        if ($report->getStatusCode() >= 400) {
            return response()->json(['error' => 'Failed to retrieve shared report', 'message' => 'لا توجد بيانات لهذا التقرير.'], $report->getStatusCode() === 404 ? 404 : 500);
        }

        return response()->json([
            'success' => true,
            'report_type' => $link->type,
            'data' => $report->getData(),
        ], 200);
    }

    public function dashboard(Request $request)
    {
        // Counts are single COUNT(*) queries instead of loading whole tables.
        $todayStart = now()->startOfDay();
        $yesterdayStart = now()->subDay()->startOfDay();
        $visibleOrders = fn () => ShipOrderData::query()->visibleTo($request->user());

        $todayShipOrders = $visibleOrders()->where('created_at', '>=', $todayStart)->latest()->get();
        $yesterdayShipOrders = $visibleOrders()->where('created_at', '>=', $yesterdayStart)
            ->where('created_at', '<', $todayStart)->latest()->get();

        return response()->json([
            'clients' => Client::count(),
            'vehicles' => Vehicle::count(),
            'drivers' => Drivers::count(),
            'shipOrders' => $visibleOrders()->count(),
            'shiplines' => ShippingLine::count(),
            'destinations' => Destination::count(),
            'opertatingOrders' => OperatingOrder::whereHas('shipOrderData', fn ($q) => $q->visibleTo($request->user()))->count(),
            'todayShipOrders' => $todayShipOrders,
            'yesterdayShipOrders' => $yesterdayShipOrders,
            'todayShipOrdersCount' => $todayShipOrders->count(),
            'yesterdayShipOrdersCount' => $yesterdayShipOrders->count(),
        ]);
    }
}
