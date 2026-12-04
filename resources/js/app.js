import './bootstrap';
import { initAdminUi, registerAdminAlpine } from './admin';
import { initAdminBookDetail, registerAdminBookDetailAlpine } from './admin-book-detail';
import { initAdminBookQuickCreate } from './admin-book-quick-create';
import { initAdminGlobalSearch } from './admin-global-search';
import { initAdminNotifications } from './admin-notifications';
import { initAuthUi, registerAuthAlpine } from './auth';
import { initCentralWarehouseUi } from './central-warehouse';
import { initCatalogStatisticsUi, initCommercialReportsUi } from './commercial-reports';
import { initExecutiveDashboardUi } from './executive-dashboard';
import { initFulfillmentDocumentsUi } from './fulfillment-documents';
import { initNotificationCenter, registerNotificationAlpine } from './notifications';
import { initBookCommercialAnalysisUi, initProcurementPricingUi } from './procurement-pricing';
import { initStorefrontUi, registerStorefrontAlpine } from './storefront';
import { initSupplierPortalUi } from './supplier-portal';
import { initTransferInventoryGrid } from './transfer-grid-branch';

/**
 * Khởi tạo dùng chung cho ứng dụng Book_Store.
 * Đảm bảo các thành phần Alpine được đăng ký trước khi Alpine khởi chạy và không tạo thực thể trùng lặp.
 */
document.addEventListener('alpine:init', () => {
    if (window.Alpine) {
        registerAdminAlpine(window.Alpine);
        registerAdminBookDetailAlpine(window.Alpine);
        registerAuthAlpine(window.Alpine);
        registerNotificationAlpine(window.Alpine);
        registerStorefrontAlpine(window.Alpine);
    }
});

if (window.Alpine) {
    registerAdminAlpine(window.Alpine);
    registerAdminBookDetailAlpine(window.Alpine);
    registerAuthAlpine(window.Alpine);
    registerNotificationAlpine(window.Alpine);
    registerStorefrontAlpine(window.Alpine);
}

const bootFrontendModules = () => {
    initNotificationCenter(document);
    initAuthUi(document);
    initStorefrontUi(document);
    initAdminUi(document);
    initAdminBookDetail(document);
    initAdminBookQuickCreate(document);
    initSupplierPortalUi(document);
    initCentralWarehouseUi(document);
    initExecutiveDashboardUi(document);
    initCommercialReportsUi(document);
    initCatalogStatisticsUi(document);
    initFulfillmentDocumentsUi(document);
    initAdminGlobalSearch(document);
    initAdminNotifications(document);
    initTransferInventoryGrid(document);
    initProcurementPricingUi(document);
    initBookCommercialAnalysisUi(document);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bootFrontendModules);
} else {
    bootFrontendModules();
}
