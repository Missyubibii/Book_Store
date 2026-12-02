<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\BookFormat;
use App\Enums\SupplierStatus;
use App\Exceptions\DomainInvariantException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SupplierOfferRequest;
use App\Http\Requests\Admin\SupplierRequest;
use App\Models\BookEdition;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Suppliers\SupplierService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Điều phối HTTP mỏng cho quản trị Nhà cung cấp, tài khoản đại diện và báo giá nhập hàng.
 *
 * Luồng xử lý:
 * Request -> SupplierController -> SupplierPolicy / FormRequest -> SupplierService -> Blade View / Redirect
 */
class SupplierController extends Controller
{
    public function __construct(
        private readonly SupplierService $supplierService,
    ) {}

    /**
     * Hiển thị danh sách nhà cung cấp toàn chiều rộng kèm hộp thoại modal tạo mới nhà cung cấp.
     *
     * Entry point: GET /quan-tri/nha-cung-cap (`admin.suppliers.index`)
     * Next step: SupplierService::paginateSuppliers() -> Blade view `admin.suppliers.index`
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Supplier::class);

        $filters = [
            'search' => trim((string) $request->query('search', '')),
            'status' => trim((string) $request->query('status', '')),
        ];

        return view('admin.suppliers.index', [
            'suppliers' => $this->supplierService->paginateSuppliers($filters),
            'filters' => $filters,
            'statusOptions' => SupplierStatus::cases(),
            'showCreateForm' => false,
        ]);
    }

    /**
     * Hiển thị màn hình tạo mới nhà cung cấp (tái sử dụng giao diện quản lý nhà cung cấp).
     */
    public function create(Request $request): View
    {
        Gate::authorize('manage', Supplier::class);

        $filters = [
            'search' => '',
            'status' => '',
        ];

        return view('admin.suppliers.index', [
            'suppliers' => $this->supplierService->paginateSuppliers($filters),
            'filters' => $filters,
            'statusOptions' => SupplierStatus::cases(),
            'showCreateForm' => true,
        ]);
    }

    /**
     * Lưu hồ sơ nhà cung cấp mới.
     */
    public function store(SupplierRequest $request): RedirectResponse
    {
        Gate::authorize('manage', Supplier::class);

        try {
            $supplier = $this->supplierService->createSupplier(
                actor: $request->user(),
                data: $request->validated(),
            );
        } catch (DomainInvariantException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.suppliers.show', $supplier)
            ->with('success', sprintf('Đã tạo nhà cung cấp %s (%s).', $supplier->name, $supplier->code));
    }

    /**
     * Hiển thị chi tiết nhà cung cấp gồm báo giá, đơn đặt mua và tài khoản đại diện liên kết.
     */
    public function show(Supplier $supplier): View
    {
        Gate::authorize('manage', $supplier);

        $supplier->load([
            'supplierUsers.user:id,name,email',
            'offers.bookEdition.book:id,title',
            'purchaseOrders' => static fn ($query) => $query->with('warehouseBranch:id,code,name')->latest()->limit(20),
        ]);

        $printedEditions = BookEdition::query()
            ->with('book:id,title')
            ->where('format', BookFormat::Printed->value)
            ->orderBy('id')
            ->get();

        $availableUsers = User::query()
            ->select(['id', 'name', 'email'])
            ->orderBy('name')
            ->limit(200)
            ->get();

        return view('admin.suppliers.show', [
            'supplier' => $supplier,
            'statusOptions' => SupplierStatus::cases(),
            'printedEditions' => $printedEditions,
            'availableUsers' => $availableUsers,
        ]);
    }

    /**
     * Cập nhật thông tin hồ sơ nhà cung cấp.
     */
    public function update(SupplierRequest $request, Supplier $supplier): RedirectResponse
    {
        Gate::authorize('manage', $supplier);

        try {
            $updated = $this->supplierService->updateSupplier(
                actor: $request->user(),
                supplier: $supplier,
                data: $request->validated(),
            );
        } catch (DomainInvariantException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.suppliers.show', $updated)
            ->with('success', sprintf('Đã cập nhật thông tin nhà cung cấp %s.', $updated->name));
    }

    /**
     * Thêm mới hoặc cập nhật báo giá và số lượng khai báo của nhà cung cấp.
     */
    public function upsertOffer(SupplierOfferRequest $request, Supplier $supplier): RedirectResponse
    {
        Gate::authorize('manage', $supplier);

        try {
            $this->supplierService->upsertOffer(
                actor: $request->user(),
                supplier: $supplier,
                data: $request->validated(),
            );
        } catch (DomainInvariantException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.suppliers.show', $supplier)
            ->with('success', 'Đã lưu báo giá và số lượng khai báo của nhà cung cấp (không làm thay đổi tồn kho hay giá bán Book_Store).');
    }

    /**
     * Liên kết tài khoản người dùng sẵn có với nhà cung cấp để truy cập Cổng nhà cung cấp.
     */
    public function linkUser(Request $request, Supplier $supplier): RedirectResponse
    {
        Gate::authorize('manage', $supplier);

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'role_label' => ['nullable', 'string', 'max:60'],
            'is_active' => ['nullable', 'boolean'],
        ], [
            'user_id.required' => 'Vui lòng chọn tài khoản người dùng cần liên kết.',
            'user_id.exists' => 'Tài khoản người dùng không tồn tại.',
        ]);

        try {
            $this->supplierService->linkUser(
                actor: $request->user(),
                supplier: $supplier,
                userId: (int) $validated['user_id'],
                roleLabel: (string) ($validated['role_label'] ?? 'representative'),
                isActive: (bool) ($validated['is_active'] ?? true),
            );
        } catch (DomainInvariantException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.suppliers.show', $supplier)
            ->with('success', 'Đã liên kết tài khoản đại diện với nhà cung cấp.');
    }

    /**
     * Hủy liên kết tài khoản đại diện khỏi nhà cung cấp.
     *
     * Entry point: DELETE /quan-tri/nha-cung-cap/{supplier}/lien-ket-tai-khoan/{user} (`admin.suppliers.users.unlink`)
     */
    public function unlinkUser(Request $request, Supplier $supplier, User $user): RedirectResponse
    {
        Gate::authorize('manage', $supplier);

        try {
            $this->supplierService->unlinkUser(
                actor: $request->user(),
                supplier: $supplier,
                userId: (int) $user->id,
            );
        } catch (DomainInvariantException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.suppliers.show', $supplier)
            ->with('success', sprintf('Đã hủy liên kết tài khoản %s khỏi nhà cung cấp %s.', $user->email, $supplier->name));
    }
}
