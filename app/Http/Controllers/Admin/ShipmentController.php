<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\BookFormat;
use App\Enums\BranchStatus;
use App\Enums\OrderStatus;
use App\Enums\ShipmentStatus;
use App\Exceptions\DomainInvariantException;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\Shipment;
use App\Services\Authorization\AuthorizationService;
use App\Services\Fulfillment\FulfillmentService;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Điều phối HTTP quản trị Vận đơn giao hàng (`shipments`) và Tiếp nhận hoàn kho (`order_returns`).
 *
 * Luồng xử lý:
 * Request -> Middleware (`auth`, `account.active`, `staff.active`)
 * -> Admin\ShipmentController -> OrderPolicy + AuthorizationService -> FulfillmentService -> Blade View / Redirect
 */
class ShipmentController extends Controller
{
    public function __construct(
        private readonly FulfillmentService $fulfillmentService,
        private readonly AuthorizationService $authorization,
    ) {}

    /**
     * Danh sách vận đơn theo phạm vi chi nhánh/kho kèm KPI phân tách trạng thái hiện tại,
     * tab trạng thái, tìm kiếm, lọc khoảng ngày và chi nhánh được phép.
     *
     * Entry point: GET /quan-tri/van-don (`admin.shipments.index`)
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Order::class);

        $accessibleBranchIds = $this->authorization->accessibleCommerceBranchIds($request->user());
        $search = trim((string) $request->query('search', ''));
        $status = trim((string) $request->query('status', ''));
        $rawBranchId = (int) $request->query('branch_id', 0);
        $dateFrom = $this->normalizeDateInput((string) $request->query('date_from', ''));
        $dateTo = $this->normalizeDateInput((string) $request->query('date_to', ''));

        $authorizedBranches = Branch::query()
            ->when($accessibleBranchIds !== null, static function (Builder $query) use ($accessibleBranchIds): void {
                $query->whereIn('id', $accessibleBranchIds);
            })
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'type']);

        $selectedBranchId = null;
        if ($rawBranchId > 0) {
            $isAllowed = $accessibleBranchIds === null || in_array($rawBranchId, $accessibleBranchIds, true);
            if ($isAllowed && $authorizedBranches->contains('id', $rawBranchId)) {
                $selectedBranchId = $rawBranchId;
            }
        }

        // Cơ sở truy vấn theo phạm vi chi nhánh được phép + chi nhánh đang chọn + khoảng ngày
        // Dùng chung cho KPI phân tách trạng thái và bộ đếm tab trạng thái để tổng luôn khớp 100%.
        $scopedBaseQuery = Shipment::query()
            ->tap(fn (Builder $query) => $this->applyBranchScope($query, $accessibleBranchIds, $selectedBranchId))
            ->tap(fn (Builder $query) => $this->applyDateRange($query, $dateFrom, $dateTo));

        $rawStatusCounts = (clone $scopedBaseQuery)
            ->select('status', DB::raw('COUNT(*) as aggregate_count'))
            ->groupBy('status')
            ->pluck('aggregate_count', 'status');

        $statusCounts = [];
        $totalCount = 0;
        foreach (ShipmentStatus::cases() as $case) {
            $count = (int) ($rawStatusCounts[$case->value] ?? 0);
            $statusCounts[$case->value] = $count;
            $totalCount += $count;
        }

        // Các nhóm KPI loại trừ lẫn nhau hoàn toàn theo `shipments.status` hiện tại
        $kpiSummary = [
            'total_count' => $totalCount,
            'preparing_count' => $statusCounts[ShipmentStatus::Preparing->value],
            'in_transit_count' => $statusCounts[ShipmentStatus::Dispatched->value] + $statusCounts[ShipmentStatus::InTransit->value],
            'dispatched_count' => $statusCounts[ShipmentStatus::Dispatched->value],
            'moving_count' => $statusCounts[ShipmentStatus::InTransit->value],
            'delivered_count' => $statusCounts[ShipmentStatus::Delivered->value],
            'failed_count' => $statusCounts[ShipmentStatus::DeliveryFailed->value],
            'return_count' => $statusCounts[ShipmentStatus::ReturnInTransit->value] + $statusCounts[ShipmentStatus::Returned->value],
            'return_in_transit_count' => $statusCounts[ShipmentStatus::ReturnInTransit->value],
            'returned_count' => $statusCounts[ShipmentStatus::Returned->value],
        ];

        $validStatus = $status !== '' && ShipmentStatus::tryFrom($status) !== null ? $status : '';

        $shipments = (clone $scopedBaseQuery)
            ->with([
                'order:id,order_code,status,payment_status,payment_method,grand_total_vnd,fulfillment_branch_id,pickup_branch_id',
                'branch:id,code,name',
                'dispatchedBy:id,name',
                'returns:id,shipment_id,return_code,sellable_quantity,damaged_quantity,received_at',
            ])
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.$search.'%';
                $query->where(static function (Builder $nested) use ($like): void {
                    $nested->where('shipment_code', 'like', $like)
                        ->orWhere('tracking_number', 'like', $like)
                        ->orWhere('carrier_name', 'like', $like)
                        ->orWhere('recipient_name_snapshot', 'like', $like)
                        ->orWhere('recipient_phone_snapshot', 'like', $like)
                        ->orWhereHas('order', static function (Builder $orderQuery) use ($like): void {
                            $orderQuery->where('order_code', 'like', $like);
                        });
                });
            })
            ->when($validStatus !== '', static function (Builder $query) use ($validStatus): void {
                $query->where('status', $validStatus);
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return view('admin.shipments.index', [
            'shipments' => $shipments,
            'kpiSummary' => $kpiSummary,
            'statusCounts' => $statusCounts,
            'authorizedBranches' => $authorizedBranches,
            'filters' => [
                'search' => $search,
                'status' => $validStatus,
                'branch_id' => $selectedBranchId !== null ? (string) $selectedBranchId : '',
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
            'statusOptions' => ShipmentStatus::cases(),
        ]);
    }

    /**
     * Chi tiết vận đơn giao hàng vật lý kèm dòng thời gian thực tế, thông tin COD/thanh toán tách biệt
     * và các bảng thao tác vận hành theo trạng thái.
     *
     * Entry point: GET /quan-tri/van-don/{shipment} (`admin.shipments.show`)
     */
    public function show(Request $request, Shipment $shipment): View
    {
        $shipment->load([
            'order.items',
            'order.user:id,name,email',
            'order.fulfillmentBranch:id,code,name',
            'order.pickupBranch:id,code,name',
            'order.latestPayment.confirmedBy:id,name',
            'order.latestPayment.reconciledBy:id,name',
            'order.returns.receivingBranch:id,code,name',
            'order.returns.receivedBy:id,name',
            'order.latestInvoice',
            'branch:id,code,name,type',
            'createdBy:id,name',
            'dispatchedBy:id,name',
            'returns.receivingBranch:id,code,name',
            'returns.receivedBy:id,name',
        ]);

        $order = $shipment->order;
        abort_if($order === null, 404, 'Không tìm thấy đơn hàng gắn với vận đơn này.');

        Gate::authorize('manage', $order);

        $accessibleBranchIds = $this->authorization->accessibleCommerceBranchIds($request->user());
        $receivingBranches = Branch::query()
            ->where('status', BranchStatus::Active->value)
            ->when($accessibleBranchIds !== null, static function (Builder $query) use ($accessibleBranchIds): void {
                $query->whereIn('id', $accessibleBranchIds);
            })
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'type']);

        $printedItems = $order->items->filter(static function ($item): bool {
            $formatValue = $item->format_snapshot instanceof BookFormat
                ? $item->format_snapshot->value
                : (string) $item->format_snapshot;

            return $formatValue === BookFormat::Printed->value;
        });

        $totalOrderedPrintedQty = (int) $printedItems->sum('quantity');
        $alreadyReturnedQty = (int) $order->returns->sum(
            static fn (OrderReturn $ret): int => (int) $ret->sellable_quantity + (int) $ret->damaged_quantity
        );
        $remainingReturnableQty = max(0, $totalOrderedPrintedQty - $alreadyReturnedQty);

        $canReceiveReturn = in_array($shipment->status, [ShipmentStatus::DeliveryFailed, ShipmentStatus::ReturnInTransit], true)
            && in_array($order->status, [OrderStatus::DeliveryFailed, OrderStatus::Delivered, OrderStatus::Completed], true)
            && $order->stock_restored_at === null
            && $remainingReturnableQty > 0;

        $timelineEvents = $this->buildRecordedTimeline($shipment);

        return view('admin.shipments.show', [
            'shipment' => $shipment,
            'order' => $order,
            'timelineEvents' => $timelineEvents,
            'receivingBranches' => $receivingBranches,
            'totalOrderedPrintedQty' => $totalOrderedPrintedQty,
            'alreadyReturnedQty' => $alreadyReturnedQty,
            'remainingReturnableQty' => $remainingReturnableQty,
            'canReceiveReturn' => $canReceiveReturn,
        ]);
    }

    /**
     * Khởi tạo vận đơn mới ở trạng thái `preparing` cho đơn hàng.
     *
     * Entry point: POST /quan-tri/don-hang/{order}/van-don (`admin.shipments.store`)
     */
    public function store(Request $request, Order $order): RedirectResponse
    {
        Gate::authorize('manage', $order);

        $validated = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'carrier_name' => ['nullable', 'string', 'max:120'],
            'tracking_number' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'branch_id.exists' => 'Chi nhánh / kho xuất hàng không hợp lệ.',
            'carrier_name.max' => 'Tên đơn vị vận chuyển không được vượt quá 120 ký tự.',
            'tracking_number.max' => 'Mã vận đơn đối tác không được vượt quá 120 ký tự.',
            'notes.max' => 'Ghi chú vận đơn không được vượt quá 500 ký tự.',
        ]);

        if (isset($validated['branch_id'])) {
            abort_unless(
                $this->authorization->canManageBranchCommerce($request->user(), (int) $validated['branch_id']),
                403,
                'Bạn không có quyền tạo vận đơn xuất từ chi nhánh/kho đã chọn.',
            );
        }

        try {
            $shipment = $this->fulfillmentService->createShipment($order, $request->user(), $validated);

            return redirect()
                ->route('admin.orders.show', $order)
                ->with('success', "Đã tạo vận đơn {$shipment->shipment_code} cho đơn hàng {$order->order_code}.");
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->route('admin.orders.show', $order)
                ->with('error', $exception->getMessage());
        }
    }

    /**
     * Bàn giao vận đơn cho đơn vị vận chuyển (`preparing` -> `dispatched`).
     *
     * Entry point: POST /quan-tri/van-don/{shipment}/xuat-giao (`admin.shipments.dispatch`)
     */
    public function dispatch(Request $request, Shipment $shipment): RedirectResponse
    {
        $order = $shipment->order;
        Gate::authorize('manage', $order ?? Order::class);

        $validated = $request->validate([
            'carrier_name' => ['nullable', 'string', 'max:120'],
            'tracking_number' => ['nullable', 'string', 'max:120'],
        ], [
            'carrier_name.max' => 'Tên đơn vị vận chuyển không được vượt quá 120 ký tự.',
            'tracking_number.max' => 'Mã vận đơn đối tác không được vượt quá 120 ký tự.',
        ]);

        try {
            $this->fulfillmentService->dispatchShipment(
                shipment: $shipment,
                actor: $request->user(),
                carrierName: $validated['carrier_name'] ?? null,
                trackingNumber: $validated['tracking_number'] ?? null,
            );

            return redirect()
                ->back()
                ->with('success', "Đã xác nhận bàn giao vận đơn {$shipment->shipment_code} cho đơn vị vận chuyển.");
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->back()
                ->with('error', $exception->getMessage());
        }
    }

    /**
     * Xác nhận vận đơn đã giao hàng thành công (`dispatched`/`in_transit` -> `delivered`).
     *
     * Entry point: POST /quan-tri/van-don/{shipment}/da-giao (`admin.shipments.deliver`)
     */
    public function deliver(Request $request, Shipment $shipment): RedirectResponse
    {
        $order = $shipment->order;
        Gate::authorize('manage', $order ?? Order::class);

        try {
            $this->fulfillmentService->confirmDelivery($shipment, $request->user());

            return redirect()
                ->back()
                ->with('success', "Đã xác nhận giao hàng thành công cho vận đơn {$shipment->shipment_code}. Lưu ý: trạng thái thanh toán COD cần được đối soát và xác nhận riêng.");
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->back()
                ->with('error', $exception->getMessage());
        }
    }

    /**
     * Ghi nhận vận đơn giao hàng thất bại (KHÔNG hoàn kho tự động trước khi nhận hàng hoàn).
     *
     * Entry point: POST /quan-tri/van-don/{shipment}/giao-that-bai (`admin.shipments.fail`)
     */
    public function fail(Request $request, Shipment $shipment): RedirectResponse
    {
        $order = $shipment->order;
        Gate::authorize('manage', $order ?? Order::class);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ], [
            'reason.required' => 'Vui lòng nhập lý do giao hàng thất bại.',
            'reason.max' => 'Lý do giao hàng thất bại không được vượt quá 500 ký tự.',
        ]);

        try {
            $this->fulfillmentService->markDeliveryFailed(
                shipment: $shipment,
                actor: $request->user(),
                reason: (string) $validated['reason'],
            );

            return redirect()
                ->back()
                ->with('success', "Đã ghi nhận giao hàng thất bại cho vận đơn {$shipment->shipment_code}. Tồn kho chỉ được hoàn khi kho tiếp nhận hàng hoàn.");
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->back()
                ->with('error', $exception->getMessage());
        }
    }

    /**
     * Tiếp nhận hàng hoàn về kho (phân tách số lượng bán lại được và số lượng hư hỏng).
     *
     * Entry point: POST /quan-tri/don-hang/{order}/hoan-hang (`admin.shipments.receive-return`)
     */
    public function receiveReturn(Request $request, Order $order): RedirectResponse
    {
        Gate::authorize('manage', $order);

        $validated = $request->validate([
            'sellable_quantity' => ['required', 'integer', 'min:0'],
            'damaged_quantity' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'max:500'],
            'receiving_branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'shipment_id' => ['nullable', 'integer', 'exists:shipments,id'],
            'return_to_shipment' => ['nullable', 'boolean'],
        ], [
            'sellable_quantity.required' => 'Vui lòng nhập số lượng hàng hoàn còn bán lại được.',
            'sellable_quantity.min' => 'Số lượng bán lại được không thể nhỏ hơn 0.',
            'damaged_quantity.required' => 'Vui lòng nhập số lượng hàng hư hỏng.',
            'damaged_quantity.min' => 'Số lượng hư hỏng không thể nhỏ hơn 0.',
            'reason.required' => 'Vui lòng nhập lý do tiếp nhận hàng hoàn.',
            'reason.max' => 'Lý do tiếp nhận hàng hoàn không được vượt quá 500 ký tự.',
        ]);

        if (isset($validated['receiving_branch_id'])) {
            abort_unless(
                $this->authorization->canManageBranchCommerce($request->user(), (int) $validated['receiving_branch_id']),
                403,
                'Bạn không có quyền tiếp nhận hàng hoàn tại chi nhánh hoặc kho đã chọn.',
            );
        }

        $redirectToShipmentId = ! empty($validated['return_to_shipment']) && isset($validated['shipment_id'])
            ? (int) $validated['shipment_id']
            : null;

        try {
            $orderReturn = $this->fulfillmentService->receiveReturn(
                order: $order,
                actor: $request->user(),
                sellableQty: (int) $validated['sellable_quantity'],
                damagedQty: (int) $validated['damaged_quantity'],
                reason: (string) $validated['reason'],
                receivingBranchId: isset($validated['receiving_branch_id']) ? (int) $validated['receiving_branch_id'] : null,
                shipmentId: isset($validated['shipment_id']) ? (int) $validated['shipment_id'] : null,
            );

            $targetRedirect = $redirectToShipmentId !== null
                ? redirect()->route('admin.shipments.show', $redirectToShipmentId)
                : redirect()->route('admin.orders.show', $order);

            return $targetRedirect
                ->with('success', "Đã lập phiếu hoàn kho {$orderReturn->return_code} (bán lại: {$orderReturn->sellable_quantity}, hư hỏng: {$orderReturn->damaged_quantity}).");
        } catch (DomainInvariantException $exception) {
            $targetRedirect = $redirectToShipmentId !== null
                ? redirect()->route('admin.shipments.show', $redirectToShipmentId)
                : redirect()->route('admin.orders.show', $order);

            return $targetRedirect->with('error', $exception->getMessage());
        }
    }

    /**
     * Giới hạn phạm vi vận đơn theo danh sách chi nhánh được phép và chi nhánh đang chọn lọc.
     *
     * @param  list<int>|null  $accessibleBranchIds
     */
    private function applyBranchScope(Builder $query, ?array $accessibleBranchIds, ?int $selectedBranchId): void
    {
        if ($accessibleBranchIds !== null) {
            $query->where(static function (Builder $nested) use ($accessibleBranchIds): void {
                $nested->whereIn('branch_id', $accessibleBranchIds)
                    ->orWhereHas('order', static function (Builder $orderQuery) use ($accessibleBranchIds): void {
                        $orderQuery->whereIn('fulfillment_branch_id', $accessibleBranchIds)
                            ->orWhereIn('pickup_branch_id', $accessibleBranchIds);
                    });
            });
        }

        if ($selectedBranchId !== null) {
            $query->where(static function (Builder $nested) use ($selectedBranchId): void {
                $nested->where('branch_id', $selectedBranchId)
                    ->orWhereHas('order', static function (Builder $orderQuery) use ($selectedBranchId): void {
                        $orderQuery->where('fulfillment_branch_id', $selectedBranchId)
                            ->orWhere('pickup_branch_id', $selectedBranchId);
                    });
            });
        }
    }

    /**
     * Áp dụng lọc khoảng ngày tạo vận đơn (`created_at`).
     */
    private function applyDateRange(Builder $query, string $dateFrom, string $dateTo): void
    {
        if ($dateFrom !== '') {
            $query->where('created_at', '>=', Carbon::createFromFormat('Y-m-d', $dateFrom)->startOfDay());
        }

        if ($dateTo !== '') {
            $query->where('created_at', '<=', Carbon::createFromFormat('Y-m-d', $dateTo)->endOfDay());
        }
    }

    /**
     * Chuẩn hóa chuỗi ngày định dạng `Y-m-d`; trả về chuỗi rỗng nếu không hợp lệ.
     */
    private function normalizeDateInput(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }

        $parsed = Carbon::createFromFormat('Y-m-d', $trimmed);

        return $parsed !== false && $parsed->format('Y-m-d') === $trimmed ? $trimmed : '';
    }

    /**
     * Xây dựng dòng thời gian CHỈ từ các dấu mốc thời gian thực tế đã lưu trong cơ sở dữ liệu.
     * Tuyệt đối không tự bịa sự kiện hành trình từ đơn vị vận chuyển.
     *
     * @return list<array{title: string, timestamp: \Illuminate\Support\Carbon, actor: string|null, detail: string|null, tone: string}>
     */
    private function buildRecordedTimeline(Shipment $shipment): array
    {
        $events = [];

        if ($shipment->created_at !== null) {
            $events[] = [
                'title' => 'Khởi tạo vận đơn',
                'timestamp' => $shipment->created_at,
                'actor' => $shipment->createdBy?->name ?? 'Hệ thống',
                'detail' => trim(sprintf(
                    'Mã vận đơn %s%s',
                    $shipment->shipment_code,
                    $shipment->branch?->name ? ' · Xuất từ '.$shipment->branch->name : '',
                )),
                'tone' => 'neutral',
            ];
        }

        if ($shipment->dispatched_at !== null) {
            $carrierInfo = trim(implode(' · ', array_filter([
                $shipment->carrier_name ? 'ĐVVC: '.$shipment->carrier_name : null,
                $shipment->tracking_number ? 'Mã theo dõi: '.$shipment->tracking_number : null,
            ])));

            $events[] = [
                'title' => 'Đã bàn giao cho đơn vị vận chuyển',
                'timestamp' => $shipment->dispatched_at,
                'actor' => $shipment->dispatchedBy?->name,
                'detail' => $carrierInfo !== '' ? $carrierInfo : 'Đã xác nhận xuất giao khỏi kho.',
                'tone' => 'info',
            ];
        }

        if ($shipment->delivered_at !== null) {
            $events[] = [
                'title' => 'Đã giao hàng thành công',
                'timestamp' => $shipment->delivered_at,
                'actor' => null,
                'detail' => 'Kiện hàng đã giao đến người nhận. Trạng thái thanh toán được theo dõi và đối soát độc lập.',
                'tone' => 'success',
            ];
        }

        if ($shipment->failed_at !== null) {
            $events[] = [
                'title' => 'Ghi nhận giao hàng thất bại',
                'timestamp' => $shipment->failed_at,
                'actor' => null,
                'detail' => ($shipment->failure_reason ?: 'Không có ghi chú lý do').' (Chưa hoàn tồn kho cho đến khi kho tiếp nhận hàng hoàn).',
                'tone' => 'danger',
            ];
        }

        foreach ($shipment->returns->sortBy('received_at') as $orderReturn) {
            if ($orderReturn->received_at !== null) {
                $events[] = [
                    'title' => "Tiếp nhận hàng hoàn ({$orderReturn->return_code})",
                    'timestamp' => $orderReturn->received_at,
                    'actor' => $orderReturn->receivedBy?->name,
                    'detail' => sprintf(
                        'Bán lại được: %d cuốn · Hư hỏng: %d cuốn%s · Lý do: %s',
                        (int) $orderReturn->sellable_quantity,
                        (int) $orderReturn->damaged_quantity,
                        $orderReturn->receivingBranch?->name ? ' · Kho nhận: '.$orderReturn->receivingBranch->name : '',
                        $orderReturn->reason ?: 'Không có',
                    ),
                    'tone' => 'warning',
                ];
            }
        }

        if ($shipment->returned_at !== null) {
            $events[] = [
                'title' => 'Vận đơn hoàn tất hoàn kho',
                'timestamp' => $shipment->returned_at,
                'actor' => null,
                'detail' => 'Vận đơn đã chuyển sang trạng thái Đã hoàn về kho.',
                'tone' => 'neutral',
            ];
        }

        usort($events, static fn (array $a, array $b): int => $a['timestamp']->getTimestamp() <=> $b['timestamp']->getTimestamp());

        return $events;
    }
}
