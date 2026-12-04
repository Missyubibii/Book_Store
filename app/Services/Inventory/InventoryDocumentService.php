<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Enums\AuditAction;
use App\Enums\BookFormat;
use App\Enums\BranchStatus;
use App\Enums\InventoryDocumentStatus;
use App\Enums\InventoryDocumentType;
use App\Exceptions\DomainInvariantException;
use App\Models\AuditLog;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\InventoryDocument;
use App\Models\InventoryDocumentLine;
use App\Models\InventoryLot;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Dịch vụ nghiệp vụ điều phối vòng đời Chứng từ kho đặc biệt có kiểm soát phê duyệt (Maker-Checker)
 * và ghi sổ kho nguyên tử đúng một lần (Exactly-Once Posting).
 *
 * Luồng nghiệp vụ:
 * Admin\InventoryDocumentController -> InventoryDocumentService::{createDocument, submitForApproval,
 * approveDocument, rejectDocument, postDocument, cancelDocument}
 * -> (chỉ khi postDocument) OrderInventoryService::{receiveStock, issueStock, adjustStock}
 * -> InventoryDocument / InventoryDocumentLine / InventoryMovement / InventoryLot / AuditLog.
 *
 * Quy tắc bất biến:
 * - Phiếu nháp, Chờ phê duyệt, Đã phê duyệt, Từ chối, Đã hủy TUYỆT ĐỐI KHÔNG làm thay đổi tồn kho.
 * - Maker-Checker nghiêm ngặt: người lập chứng từ (`created_by`) KHÔNG ĐƯỢC tự phê duyệt hoặc từ chối
 *   chứng từ của chính mình, kể cả Super Admin.
 * - Ghi sổ đúng một lần: chỉ chứng từ `approved` mới được ghi sổ, khóa nguyên tử bằng trạng thái + `posting_idempotency_key`.
 * - Chứng từ `posted` là bất biến, không cho phép hủy hoặc xóa.
 */
class InventoryDocumentService
{
    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly OrderInventoryService $orderInventory,
    ) {}

    public function isAvailable(): bool
    {
        return Schema::hasTable('inventory_documents') && Schema::hasTable('inventory_document_lines');
    }

    /**
     * Lập chứng từ kho đặc biệt ở trạng thái Phiếu nháp (hoặc gửi duyệt ngay).
     * Tuyệt đối không thay đổi tồn kho.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws DomainInvariantException
     */
    public function createDocument(User $actor, array $data, bool $submitImmediately = false): InventoryDocument
    {
        $this->ensureTablesReady();

        $documentType = $this->resolveDocumentType($data['document_type'] ?? null);
        $operationSubtype = trim((string) ($data['operation_subtype'] ?? ''));
        $allowedSubtypes = $documentType->allowedSubtypes();

        if (! array_key_exists($operationSubtype, $allowedSubtypes)) {
            throw new DomainInvariantException(
                'Loại nghiệp vụ con không hợp lệ đối với loại chứng từ đã chọn.',
                'inventory_document.invalid_subtype',
                422,
            );
        }

        $branch = $this->resolveAuthorizedActiveBranch($actor, $data['branch_id'] ?? null);

        $referenceCode = trim((string) ($data['reference_code'] ?? ''));
        if ($referenceCode === '') {
            throw new DomainInvariantException(
                'Vui lòng nhập mã tham chiếu chứng từ.',
                'inventory_document.reference_code_required',
                422,
            );
        }

        $reason = trim((string) ($data['reason'] ?? ''));
        if ($reason === '') {
            throw new DomainInvariantException(
                'Vui lòng nhập lý do nghiệp vụ cho chứng từ kho.',
                'inventory_document.reason_required',
                422,
            );
        }

        $originOrRecipient = trim((string) ($data['origin_or_recipient'] ?? ''));
        $requiresOriginOrRecipient = $documentType === InventoryDocumentType::ExceptionalReceipt
            || ($documentType === InventoryDocumentType::ExceptionalIssue && in_array($operationSubtype, ['gift', 'internal_use'], true));

        if ($requiresOriginOrRecipient && $originOrRecipient === '') {
            throw new DomainInvariantException(
                'Vui lòng nhập nguồn tiếp nhận hoặc đơn vị/người nhận cho loại nghiệp vụ này.',
                'inventory_document.origin_or_recipient_required',
                422,
            );
        }

        $rawLines = $data['lines'] ?? [];
        if (! is_array($rawLines) || $rawLines === []) {
            throw new DomainInvariantException(
                'Chứng từ kho phải có ít nhất một dòng phiên bản sách in.',
                'inventory_document.lines_required',
                422,
            );
        }

        $normalizedLines = $this->validateAndNormalizeLines($rawLines, $documentType, $branch->id);

        $referenceDate = isset($data['reference_date']) && trim((string) $data['reference_date']) !== ''
            ? trim((string) $data['reference_date'])
            : null;
        $notes = isset($data['notes']) && trim((string) $data['notes']) !== ''
            ? trim((string) $data['notes'])
            : null;

        return DB::transaction(function () use (
            $actor,
            $documentType,
            $operationSubtype,
            $branch,
            $originOrRecipient,
            $referenceCode,
            $referenceDate,
            $reason,
            $notes,
            $normalizedLines,
            $submitImmediately,
        ): InventoryDocument {
            $now = now();
            $status = $submitImmediately
                ? InventoryDocumentStatus::PendingApproval
                : InventoryDocumentStatus::Draft;

            $document = InventoryDocument::query()->create([
                'document_code' => $this->generateDocumentCode($documentType),
                'document_type' => $documentType,
                'operation_subtype' => $operationSubtype,
                'branch_id' => $branch->id,
                'status' => $status,
                'origin_or_recipient' => $originOrRecipient !== '' ? $originOrRecipient : null,
                'reference_code' => $referenceCode,
                'reference_date' => $referenceDate,
                'reason' => $reason,
                'notes' => $notes,
                'created_by' => $actor->id,
                'submitted_at' => $submitImmediately ? $now : null,
            ]);

            foreach ($normalizedLines as $line) {
                InventoryDocumentLine::query()->create([
                    'inventory_document_id' => $document->id,
                    'book_edition_id' => $line['book_edition_id'],
                    'quantity' => $line['quantity'],
                    'recorded_physical_quantity' => $line['recorded_physical_quantity'],
                    'recorded_reserved_quantity' => $line['recorded_reserved_quantity'],
                    'cost_mode' => $line['cost_mode'],
                    'unit_cost_vnd' => $line['unit_cost_vnd'],
                    'cost_note' => $line['cost_note'],
                ]);
            }

            $this->recordAuditLog(
                actor: $actor,
                document: $document,
                oldValues: [],
                newValues: [
                    'event' => $submitImmediately ? 'inventory_document_created_and_submitted' : 'inventory_document_created',
                    'document_code' => $document->document_code,
                    'document_type' => $documentType->value,
                    'operation_subtype' => $operationSubtype,
                    'branch_id' => $branch->id,
                    'status' => $status->value,
                    'line_count' => count($normalizedLines),
                ],
                reason: $reason,
            );

            return $document->load(['branch', 'lines.bookEdition.book', 'creator']);
        });
    }

    /**
     * Gửi chứng từ nháp lên trạng thái Chờ phê duyệt.
     *
     * @throws DomainInvariantException
     */
    public function submitForApproval(InventoryDocument $document, User $actor): InventoryDocument
    {
        $this->ensureTablesReady();
        $this->assertActorAuthorizedForBranch($actor, (int) $document->branch_id);

        return DB::transaction(function () use ($document, $actor): InventoryDocument {
            $fresh = InventoryDocument::query()->findOrFail($document->id);

            if ($fresh->status !== InventoryDocumentStatus::Draft) {
                throw new DomainInvariantException(
                    'Chỉ có thể gửi phê duyệt chứng từ đang ở trạng thái Phiếu nháp.',
                    'inventory_document.invalid_status_for_submit',
                    422,
                );
            }

            $oldStatus = $fresh->status->value;
            $fresh->status = InventoryDocumentStatus::PendingApproval;
            $fresh->submitted_at = now();
            $fresh->save();

            $this->recordAuditLog(
                actor: $actor,
                document: $fresh,
                oldValues: ['status' => $oldStatus],
                newValues: [
                    'event' => 'inventory_document_submitted',
                    'document_code' => $fresh->document_code,
                    'status' => $fresh->status->value,
                ],
                reason: 'Gửi phê duyệt chứng từ kho '.$fresh->document_code,
            );

            return $fresh->load(['branch', 'lines.bookEdition.book', 'creator']);
        });
    }

    /**
     * Phê duyệt chứng từ kho theo nguyên tắc Maker-Checker nghiêm ngặt (không miễn trừ Super Admin).
     * Tuyệt đối không thay đổi tồn kho.
     *
     * @throws DomainInvariantException
     */
    public function approveDocument(InventoryDocument $document, User $actor): InventoryDocument
    {
        $this->ensureTablesReady();
        $this->assertActorAuthorizedForBranch($actor, (int) $document->branch_id);

        if ((int) $document->created_by === (int) $actor->id) {
            throw new DomainInvariantException(
                'Vi phạm nguyên tắc kiểm soát hai cấp (Maker-Checker): người lập chứng từ không được tự phê duyệt chứng từ của chính mình.',
                'inventory_document.self_approval_forbidden',
                403,
            );
        }

        return DB::transaction(function () use ($document, $actor): InventoryDocument {
            $fresh = InventoryDocument::query()->findOrFail($document->id);

            if ($fresh->status !== InventoryDocumentStatus::PendingApproval) {
                throw new DomainInvariantException(
                    'Chỉ có thể phê duyệt chứng từ đang ở trạng thái Chờ phê duyệt.',
                    'inventory_document.invalid_status_for_approve',
                    422,
                );
            }

            $oldStatus = $fresh->status->value;
            $fresh->status = InventoryDocumentStatus::Approved;
            $fresh->approved_by = $actor->id;
            $fresh->approved_at = now();
            $fresh->save();

            $this->recordAuditLog(
                actor: $actor,
                document: $fresh,
                oldValues: ['status' => $oldStatus],
                newValues: [
                    'event' => 'inventory_document_approved',
                    'document_code' => $fresh->document_code,
                    'status' => $fresh->status->value,
                    'approved_by' => $actor->id,
                ],
                reason: 'Phê duyệt chứng từ kho '.$fresh->document_code,
            );

            return $fresh->load(['branch', 'lines.bookEdition.book', 'creator', 'approver']);
        });
    }

    /**
     * Từ chối chứng từ kho đang chờ phê duyệt (áp dụng Maker-Checker & phân quyền kho).
     *
     * @throws DomainInvariantException
     */
    public function rejectDocument(InventoryDocument $document, User $actor, string $reason): InventoryDocument
    {
        $this->ensureTablesReady();
        $this->assertActorAuthorizedForBranch($actor, (int) $document->branch_id);

        if ((int) $document->created_by === (int) $actor->id) {
            throw new DomainInvariantException(
                'Người lập chứng từ không được tự từ chối chứng từ của chính mình. Vui lòng sử dụng thao tác Hủy chứng từ.',
                'inventory_document.self_rejection_forbidden',
                403,
            );
        }

        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new DomainInvariantException(
                'Vui lòng nhập lý do từ chối chứng từ kho.',
                'inventory_document.rejection_reason_required',
                422,
            );
        }

        return DB::transaction(function () use ($document, $actor, $cleanReason): InventoryDocument {
            $fresh = InventoryDocument::query()->findOrFail($document->id);

            if ($fresh->status !== InventoryDocumentStatus::PendingApproval) {
                throw new DomainInvariantException(
                    'Chỉ có thể từ chối chứng từ đang ở trạng thái Chờ phê duyệt.',
                    'inventory_document.invalid_status_for_reject',
                    422,
                );
            }

            $oldStatus = $fresh->status->value;
            $fresh->status = InventoryDocumentStatus::Rejected;
            $fresh->rejected_by = $actor->id;
            $fresh->rejected_at = now();
            $fresh->rejection_reason = Str::limit($cleanReason, 500, '');
            $fresh->save();

            $this->recordAuditLog(
                actor: $actor,
                document: $fresh,
                oldValues: ['status' => $oldStatus],
                newValues: [
                    'event' => 'inventory_document_rejected',
                    'document_code' => $fresh->document_code,
                    'status' => $fresh->status->value,
                    'rejected_by' => $actor->id,
                    'rejection_reason' => $fresh->rejection_reason,
                ],
                reason: $cleanReason,
            );

            return $fresh->load(['branch', 'lines.bookEdition.book', 'creator', 'rejector']);
        });
    }

    /**
     * Hủy chứng từ chưa ghi sổ (`draft`, `pending_approval`, `approved`).
     * Tuyệt đối không cho phép hủy chứng từ đã ghi sổ (`posted`).
     *
     * @throws DomainInvariantException
     */
    public function cancelDocument(InventoryDocument $document, User $actor): InventoryDocument
    {
        $this->ensureTablesReady();
        $this->assertActorAuthorizedForBranch($actor, (int) $document->branch_id);

        return DB::transaction(function () use ($document, $actor): InventoryDocument {
            $fresh = InventoryDocument::query()->findOrFail($document->id);

            if ($fresh->status === InventoryDocumentStatus::Posted) {
                throw new DomainInvariantException(
                    'Chứng từ đã ghi sổ kho là bất biến và không thể hủy hoặc xóa.',
                    'inventory_document.cannot_cancel_posted',
                    422,
                );
            }

            if (! in_array($fresh->status, [
                InventoryDocumentStatus::Draft,
                InventoryDocumentStatus::PendingApproval,
                InventoryDocumentStatus::Approved,
            ], true)) {
                throw new DomainInvariantException(
                    'Chứng từ ở trạng thái hiện tại không thể hủy.',
                    'inventory_document.invalid_status_for_cancel',
                    422,
                );
            }

            $oldStatus = $fresh->status->value;
            $fresh->status = InventoryDocumentStatus::Cancelled;
            $fresh->cancelled_by = $actor->id;
            $fresh->cancelled_at = now();
            $fresh->save();

            $this->recordAuditLog(
                actor: $actor,
                document: $fresh,
                oldValues: ['status' => $oldStatus],
                newValues: [
                    'event' => 'inventory_document_cancelled',
                    'document_code' => $fresh->document_code,
                    'status' => $fresh->status->value,
                    'cancelled_by' => $actor->id,
                ],
                reason: 'Hủy chứng từ kho '.$fresh->document_code,
            );

            return $fresh->load(['branch', 'lines.bookEdition.book', 'creator', 'canceller']);
        });
    }

    /**
     * Ghi sổ kho nguyên tử đúng một lần (Exactly-Once Posting) cho chứng từ đã được phê duyệt.
     *
     * @throws DomainInvariantException
     */
    public function postDocument(InventoryDocument $document, User $actor): InventoryDocument
    {
        $this->ensureTablesReady();
        $this->assertActorAuthorizedForBranch($actor, (int) $document->branch_id);

        return DB::transaction(function () use ($document, $actor): InventoryDocument {
            $fresh = InventoryDocument::query()
                ->with(['lines.bookEdition'])
                ->findOrFail($document->id);

            if ($fresh->status === InventoryDocumentStatus::Posted) {
                throw new DomainInvariantException(
                    'Chứng từ này đã được ghi sổ kho trước đó và không thể ghi sổ lại.',
                    'inventory_document.already_posted',
                    409,
                );
            }

            if ($fresh->status !== InventoryDocumentStatus::Approved) {
                throw new DomainInvariantException(
                    'Chỉ có thể ghi sổ kho cho chứng từ đã được phê duyệt.',
                    'inventory_document.invalid_status_for_post',
                    422,
                );
            }

            $now = now();
            $idempotencyKey = sprintf('inv_doc_post:%d', $fresh->id);

            // Khóa nguyên tử chống ghi sổ trùng lặp (Exactly-Once Posting).
            $claimed = InventoryDocument::query()
                ->where('id', $fresh->id)
                ->where('status', InventoryDocumentStatus::Approved->value)
                ->whereNull('posted_at')
                ->whereNull('posting_idempotency_key')
                ->update([
                    'status' => InventoryDocumentStatus::Posted->value,
                    'posted_by' => $actor->id,
                    'posted_at' => $now,
                    'posting_idempotency_key' => $idempotencyKey,
                    'updated_at' => $now,
                ]);

            if ($claimed === 0) {
                throw new DomainInvariantException(
                    'Chứng từ này đã được ghi sổ kho hoặc đang được xử lý đồng thời.',
                    'inventory_document.already_posted',
                    409,
                );
            }

            $branchId = (int) $fresh->branch_id;
            $postedLines = 0;

            foreach ($fresh->lines as $line) {
                $edition = $line->bookEdition;
                if ($edition === null || $edition->format !== BookFormat::Printed) {
                    throw new DomainInvariantException(
                        'Chứng từ chứa phiên bản không phải sách in vật lý hợp lệ.',
                        'inventory_document.non_physical_edition',
                        422,
                    );
                }

                $movement = null;

                if ($fresh->document_type === InventoryDocumentType::ExceptionalReceipt) {
                    $movement = $this->orderInventory->receiveStock(
                        edition: $edition,
                        quantity: (int) $line->quantity,
                        actor: $actor,
                        reason: $fresh->reason,
                        notes: $fresh->notes,
                        idempotencyKey: null,
                        branchId: $branchId,
                        sourceType: $fresh->operation_subtype,
                        unitCostVnd: $line->cost_mode === 'known' ? $line->unit_cost_vnd : null,
                        referenceCode: $fresh->reference_code,
                    );
                } elseif ($fresh->document_type === InventoryDocumentType::ExceptionalIssue) {
                    $movement = $this->orderInventory->issueStock(
                        edition: $edition,
                        quantity: (int) $line->quantity,
                        actor: $actor,
                        reason: $fresh->reason,
                        notes: $fresh->notes,
                        idempotencyKey: null,
                        branchId: $branchId,
                        purpose: $fresh->operation_subtype,
                        recipient: $fresh->origin_or_recipient,
                        referenceCode: $fresh->reference_code,
                    );
                } elseif ($fresh->document_type === InventoryDocumentType::InventoryCount) {
                    [$currentPhysical, $currentReserved] = $this->snapshotBranchEditionStock($branchId, (int) $edition->id);

                    if ($line->recorded_physical_quantity !== null && $currentPhysical !== (int) $line->recorded_physical_quantity) {
                        throw new DomainInvariantException(
                            'Tồn kho đã thay đổi từ lúc lập phiếu kiểm kê. Vui lòng kiểm kê lại.',
                            'inventory_document.stale_count',
                            409,
                        );
                    }

                    $countedQty = (int) $line->quantity;
                    if ($countedQty < $currentReserved) {
                        throw new DomainInvariantException(
                            sprintf(
                                'Số lượng kiểm kê thực tế (%d) không được nhỏ hơn số lượng đang giữ chỗ (%d) tại kho này.',
                                $countedQty,
                                $currentReserved,
                            ),
                            'inventory_document.below_reserved',
                            422,
                        );
                    }

                    if ($countedQty !== $currentPhysical) {
                        $movement = $this->orderInventory->adjustStock(
                            edition: $edition,
                            targetQuantity: $countedQty,
                            actor: $actor,
                            reason: $fresh->reason,
                            notes: $fresh->notes,
                            idempotencyKey: null,
                            branchId: $branchId,
                            unitCostVnd: $line->cost_mode === 'known' ? $line->unit_cost_vnd : null,
                            referenceCode: $fresh->reference_code,
                        );
                    }
                }

                if ($movement !== null) {
                    // Gắn `reference_id = $fresh->id` cho toàn bộ các dòng sổ cái phát sinh từ dòng chứng từ này
                    // (giữ nguyên `reference_type` nghiệp vụ như `issue_damaged`, `issue_gift`, `count_adjustment_shortage`...)
                    // để truy vết trọn vẹn mọi lô FIFO bị tiêu thụ trực tiếp từ `InventoryDocument::movements()`.
                    \App\Models\InventoryMovement::query()
                        ->where('book_edition_id', $edition->id)
                        ->where('branch_id', $branchId)
                        ->where('id', '>=', $movement->id)
                        ->update([
                            'reference_id' => $fresh->id,
                        ]);

                    $line->inventory_movement_id = (int) $movement->id;
                    $line->inventory_lot_id = $movement->inventory_lot_id !== null ? (int) $movement->inventory_lot_id : null;
                    $line->save();
                    $postedLines++;
                }
            }

            $fresh->refresh();

            $this->recordAuditLog(
                actor: $actor,
                document: $fresh,
                oldValues: ['status' => InventoryDocumentStatus::Approved->value],
                newValues: [
                    'event' => 'inventory_document_posted',
                    'document_code' => $fresh->document_code,
                    'document_type' => $fresh->document_type->value,
                    'branch_id' => $branchId,
                    'status' => InventoryDocumentStatus::Posted->value,
                    'posted_by' => $actor->id,
                    'posted_movements_count' => $postedLines,
                ],
                reason: 'Ghi sổ kho chứng từ '.$fresh->document_code,
            );

            return $fresh->load(['branch', 'lines.bookEdition.book', 'creator', 'approver', 'poster']);
        });
    }

    /**
     * @throws DomainInvariantException
     */
    private function ensureTablesReady(): void
    {
        if (! $this->isAvailable()) {
            throw new DomainInvariantException(
                'Bảng dữ liệu chứng từ kho chưa được khởi tạo. Vui lòng chạy migration trước khi sử dụng.',
                'inventory_document.tables_missing',
                503,
            );
        }
    }

    /**
     * @throws DomainInvariantException
     */
    private function resolveDocumentType(mixed $rawType): InventoryDocumentType
    {
        if ($rawType instanceof InventoryDocumentType) {
            return $rawType;
        }

        $type = is_string($rawType) ? InventoryDocumentType::tryFrom(trim($rawType)) : null;
        if ($type === null) {
            throw new DomainInvariantException(
                'Loại chứng từ kho không hợp lệ.',
                'inventory_document.invalid_type',
                422,
            );
        }

        return $type;
    }

    /**
     * @throws DomainInvariantException
     */
    private function resolveAuthorizedActiveBranch(User $actor, mixed $rawBranchId): Branch
    {
        if (! is_numeric($rawBranchId) || (int) $rawBranchId <= 0) {
            throw new DomainInvariantException(
                'Vui lòng chọn kho/chi nhánh cụ thể để lập chứng từ.',
                'inventory_document.branch_required',
                422,
            );
        }

        $branchId = (int) $rawBranchId;
        $this->assertActorAuthorizedForBranch($actor, $branchId);

        $branch = Branch::query()
            ->where('id', $branchId)
            ->where('status', BranchStatus::Active->value)
            ->first();

        if ($branch === null) {
            throw new DomainInvariantException(
                'Kho/chi nhánh được chọn không tồn tại hoặc đang ngừng hoạt động.',
                'inventory_document.invalid_branch',
                422,
            );
        }

        return $branch;
    }

    /**
     * @throws DomainInvariantException
     */
    public function assertActorAuthorizedForBranch(User $actor, int $branchId): void
    {
        $accessibleBranchIds = $this->authorization->accessibleCommerceBranchIds($actor);

        if ($accessibleBranchIds === []) {
            throw new DomainInvariantException(
                'Bạn không có quyền truy cập chức năng chứng từ kho.',
                'inventory_document.forbidden',
                403,
            );
        }

        if ($accessibleBranchIds !== null && ! in_array($branchId, $accessibleBranchIds, true)) {
            throw new DomainInvariantException(
                'Bạn không có quyền thao tác chứng từ kho tại chi nhánh/kho này.',
                'inventory_document.branch_forbidden',
                403,
            );
        }
    }

    /**
     * @param  array<int, mixed>  $rawLines
     * @return list<array{
     *     book_edition_id: int,
     *     quantity: int,
     *     recorded_physical_quantity: int|null,
     *     recorded_reserved_quantity: int|null,
     *     cost_mode: string,
     *     unit_cost_vnd: int|null,
     *     cost_note: string|null
     * }>
     *
     * @throws DomainInvariantException
     */
    private function validateAndNormalizeLines(array $rawLines, InventoryDocumentType $documentType, int $branchId): array
    {
        $seenEditionIds = [];
        $editionIds = [];

        foreach ($rawLines as $row) {
            if (! is_array($row)) {
                throw new DomainInvariantException(
                    'Dữ liệu dòng chứng từ không hợp lệ.',
                    'inventory_document.invalid_line',
                    422,
                );
            }

            $editionId = isset($row['book_edition_id']) && is_numeric($row['book_edition_id'])
                ? (int) $row['book_edition_id']
                : 0;

            if ($editionId <= 0) {
                throw new DomainInvariantException(
                    'Mỗi dòng chứng từ phải chọn một phiên bản sách in hợp lệ.',
                    'inventory_document.invalid_edition',
                    422,
                );
            }

            if (isset($seenEditionIds[$editionId])) {
                throw new DomainInvariantException(
                    'Không được khai báo trùng cùng một phiên bản sách trong một chứng từ kho.',
                    'inventory_document.duplicate_edition',
                    422,
                );
            }

            $seenEditionIds[$editionId] = true;
            $editionIds[] = $editionId;
        }

        $editionsById = BookEdition::query()
            ->whereIn('id', $editionIds)
            ->get()
            ->keyBy('id');

        $normalized = [];

        foreach ($rawLines as $row) {
            $editionId = (int) $row['book_edition_id'];
            $edition = $editionsById->get($editionId);

            if ($edition === null || $edition->format !== BookFormat::Printed) {
                throw new DomainInvariantException(
                    'Chứng từ kho chỉ áp dụng cho phiên bản sách in vật lý (không áp dụng cho eBook).',
                    'inventory_document.non_physical_edition',
                    422,
                );
            }

            if (! isset($row['quantity']) || ! is_numeric($row['quantity'])) {
                throw new DomainInvariantException(
                    'Số lượng trên từng dòng chứng từ phải là số nguyên hợp lệ.',
                    'inventory_document.invalid_quantity',
                    422,
                );
            }

            $quantity = (int) $row['quantity'];
            if ($documentType === InventoryDocumentType::InventoryCount) {
                if ($quantity < 0 || $quantity > OrderInventoryService::MAX_STOCK_QUANTITY) {
                    throw new DomainInvariantException(
                        'Số lượng kiểm kê thực tế phải lớn hơn hoặc bằng 0 và không vượt giới hạn tối đa.',
                        'inventory_document.invalid_quantity',
                        422,
                    );
                }
            } elseif ($quantity <= 0 || $quantity > OrderInventoryService::MAX_STOCK_QUANTITY) {
                throw new DomainInvariantException(
                    'Số lượng nhập/xuất kho phải là số nguyên dương lớn hơn 0.',
                    'inventory_document.invalid_quantity',
                    422,
                );
            }

            $costMode = trim((string) ($row['cost_mode'] ?? 'unknown'));
            if (! in_array($costMode, ['known', 'unknown'], true)) {
                $costMode = 'unknown';
            }

            $unitCostVnd = null;
            if ($costMode === 'known') {
                $rawCost = $row['unit_cost_vnd'] ?? null;
                if ($rawCost === null || $rawCost === '' || ! is_numeric($rawCost) || (int) $rawCost < 0) {
                    throw new DomainInvariantException(
                        'Khi chọn giá vốn xác định, đơn giá vốn (VNĐ) phải là số nguyên >= 0.',
                        'inventory_document.invalid_unit_cost',
                        422,
                    );
                }
                $unitCostVnd = (int) $rawCost;
            }

            $costNote = isset($row['cost_note']) && trim((string) $row['cost_note']) !== ''
                ? Str::limit(trim((string) $row['cost_note']), 255, '')
                : null;

            $recordedPhysical = null;
            $recordedReserved = null;
            if ($documentType === InventoryDocumentType::InventoryCount) {
                [$recordedPhysical, $recordedReserved] = $this->snapshotBranchEditionStock($branchId, $editionId);
            }

            $normalized[] = [
                'book_edition_id' => $editionId,
                'quantity' => $quantity,
                'recorded_physical_quantity' => $recordedPhysical,
                'recorded_reserved_quantity' => $recordedReserved,
                'cost_mode' => $costMode,
                'unit_cost_vnd' => $unitCostVnd,
                'cost_note' => $costNote,
            ];
        }

        return $normalized;
    }

    /**
     * Chụp ảnh tồn kho vật lý và tồn đang giữ chỗ của một phiên bản tại một kho cụ thể.
     *
     * @return array{0: int, 1: int}
     */
    private function snapshotBranchEditionStock(int $branchId, int $editionId): array
    {
        if (! Schema::hasTable('inventory_lots')) {
            $stock = (int) BookEdition::query()->where('id', $editionId)->value('stock_quantity');

            return [$stock, 0];
        }

        $row = InventoryLot::query()
            ->where('branch_id', $branchId)
            ->where('book_edition_id', $editionId)
            ->where('remaining_quantity', '>', 0)
            ->selectRaw('COALESCE(SUM(remaining_quantity), 0) as physical_qty, COALESCE(SUM(reserved_quantity), 0) as reserved_qty')
            ->first();

        return [
            (int) ($row?->physical_qty ?? 0),
            (int) ($row?->reserved_qty ?? 0),
        ];
    }

    private function generateDocumentCode(InventoryDocumentType $type): string
    {
        $prefix = $type->codePrefix();
        $datePart = now()->format('Ymd');

        do {
            $code = sprintf('%s-%s-%s', $prefix, $datePart, Str::upper(Str::random(5)));
        } while (InventoryDocument::query()->where('document_code', $code)->exists());

        return $code;
    }

    /**
     * @param  array<string, mixed>  $oldValues
     * @param  array<string, mixed>  $newValues
     */
    private function recordAuditLog(
        User $actor,
        InventoryDocument $document,
        array $oldValues,
        array $newValues,
        string $reason,
    ): void {
        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        AuditLog::query()->create([
            'actor_id' => $actor->id,
            'action' => AuditAction::InventoryAdjusted,
            'subject_type' => 'inventory_document',
            'subject_id' => $document->id,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'reason' => Str::limit($reason, 255, ''),
            'created_at' => now(),
        ]);
    }
}
