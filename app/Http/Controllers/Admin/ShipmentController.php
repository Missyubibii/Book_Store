<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\ShipmentStatus;
use App\Exceptions\DomainInvariantException;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Shipment;
use App\Services\Authorization\AuthorizationService;
use App\Services\Fulfillment\FulfillmentService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
     * Danh sách vận đơn theo phạm vi chi nhánh/kho kèm lọc tìm kiếm và trạng thái.
     *
     * Entry point: GET /quan-tri/van-don (`admin.shipments.index`)
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Order::class);

        $accessibleBranchIds = $this->authorization->accessibleCommerceBranchIds($request->user());
        $search = trim((string) $request->query('search', ''));
        $status = trim((string) $request->query('status', ''));

        $shipments = Shipment::query()
            ->with([
                'order:id,order_code,status,payment_status,grand_total_vnd,fulfillment_branch_id,pickup_branch_id',
                'branch:id,name',
                'dispatchedBy:id,name',
            ])
            ->when($accessibleBranchIds !== null, static function (Builder $query) use ($accessibleBranchIds): void {
                $query->where(static function (Builder $nested) use ($accessibleBranchIds): void {
                    $nested->whereIn('branch_id', $accessibleBranchIds)
                        ->orWhereHas('order', static function (Builder $orderQuery) use ($accessibleBranchIds): void {
                            $orderQuery->whereIn('fulfillment_branch_id', $accessibleBranchIds)
                                ->orWhereIn('pickup_branch_id', $accessibleBranchIds);
                        });
                });
            })
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.$search.'%';
                $query->where(function (Builder $nested) use ($like): void {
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
            ->when($status !== '' && ShipmentStatus::tryFrom($status) !== null, static function (Builder $query) use ($status): void {
                $query->where('status', $status);
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return view('admin.shipments.index', [
            'shipments' => $shipments,
            'filters' => [
                'search' => $search,
                'status' => $status,
            ],
            'statusOptions' => ShipmentStatus::cases(),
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
                ->with('success', "Đã xác nhận giao hàng thành công cho vận đơn {$shipment->shipment_code}.");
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
        ], [
            'sellable_quantity.required' => 'Vui lòng nhập số lượng hàng hoàn còn bán lại được.',
            'sellable_quantity.min' => 'Số lượng bán lại được không thể nhỏ hơn 0.',
            'damaged_quantity.required' => 'Vui lòng nhập số lượng hàng hư hỏng.',
            'damaged_quantity.min' => 'Số lượng hư hỏng không thể nhỏ hơn 0.',
            'reason.required' => 'Vui lòng nhập lý do tiếp nhận hàng hoàn.',
        ]);

        if (isset($validated['receiving_branch_id'])) {
            abort_unless(
                $this->authorization->canManageBranchCommerce($request->user(), (int) $validated['receiving_branch_id']),
                403,
                'Bạn không có quyền tiếp nhận hàng hoàn tại chi nhánh hoặc kho đã chọn.',
            );
        }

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

            return redirect()
                ->route('admin.orders.show', $order)
                ->with('success', "Đã lập phiếu hoàn kho {$orderReturn->return_code} (bán lại: {$orderReturn->sellable_quantity}, hư hỏng: {$orderReturn->damaged_quantity}).");
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->route('admin.orders.show', $order)
                ->with('error', $exception->getMessage());
        }
    }
}
