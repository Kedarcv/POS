<?php

use CodeIgniter\Router\RouteCollection;

/**
 * @var RouteCollection $routes
 */
$routes->setDefaultController('Login');

$routes->get('/', 'Login::index');
$routes->get('login', 'Login::index');
$routes->post('login', 'Login::index');
$routes->get('login/forgot', 'Login::forgot');
$routes->post('login/send_code', 'Login::sendCode');
$routes->post('login/reset_password', 'Login::resetPassword');
$routes->post('migrate', 'Login::migrate');

$routes->get('dashboard', 'Dashboard::index');
$routes->get('admin_data', 'Admin_data::getIndex');
$routes->post('admin_data/import', 'Admin_data::postImport');
$routes->post('admin_data/clear_operational', 'Admin_data::postClearOperational');
$routes->post('admin_data/checkStock', 'Admin_data::postCheckStock');
$routes->post('admin_data/replaceStock', 'Admin_data::postReplaceStock');
$routes->post('admin_data/checkAccounts', 'Admin_data::postCheckAccounts');
$routes->post('admin_data/loadAccounts', 'Admin_data::postLoadAccounts');

// Secure_Controller redirects denied users to no_access/<module_id>/<submodule_id>
// (no literal "index" segment, and the method is getIndex — these must match exactly).
$routes->get('no_access/(:segment)', 'No_access::getIndex/$1');
$routes->get('no_access/(:segment)/(:segment)', 'No_access::getIndex/$1/$2');

// A controller named here gets no automatic addresses, so all of its pages are listed.
$routes->add('reports', 'Reports::getIndex');
$routes->add('reports/index', 'Reports::getIndex');
$routes->add('reports/get_detailed_sales_row/(:num)', 'Reports::getGet_detailed_sales_row/$1');
$routes->add('reports/get_detailed_receivings_row/(:num)', 'Reports::getGet_detailed_receivings_row/$1');
$routes->add('reports/summary_(:any)/(:any)/(:any)', 'Reports::Summary_$1/$2/$3/$4');
$routes->add('reports/summary_expenses_categories', 'Reports::date_input_only');
$routes->add('reports/summary_payments', 'Reports::date_input_only');
$routes->add('reports/summary_discounts', 'Reports::summary_discounts_input');
$routes->add('reports/summary_(:any)', 'Reports::date_input');

$routes->add('reports/graphical_(:any)/(:any)/(:any)', 'Reports::Graphical_$1/$2/$3/$4');
$routes->add('reports/graphical_summary_expenses_categories', 'Reports::date_input_only');
$routes->add('reports/graphical_summary_discounts', 'Reports::summary_discounts_input');
$routes->add('reports/graphical_(:any)', 'Reports::date_input');

$routes->add('reports/inventory_(:any)/(:any)', 'Reports::Inventory_$1/$2');
$routes->add('reports/inventory_low', 'Reports::inventory_low');
$routes->add('reports/inventory_summary', 'Reports::inventory_summary_input');
$routes->add('reports/inventory_summary/(:any)/(:any)/(:any)', 'Reports::inventory_summary/$1/$2/$3');
$routes->add('reports/end_of_day', 'Reports::end_of_day');
$routes->add('reports/returned_goods', 'Reports::returned_goods');
$routes->add('reports/fiscal_sales', 'Reports::fiscal_sales');
$routes->add('reports/stock_account', 'Reports::stock_account');
$routes->add('reports/profit_loss', 'Reports::profit_loss');
$routes->add('reports/stock_take', 'Reports::stock_take_input');
$routes->add('reports/stock_take_sheet', 'Reports::stock_take');
$routes->add('reports/stock_take_export', 'Reports::stock_take_export');

$routes->add('reports/detailed_(:any)/(:any)/(:any)/(:any)', 'Reports::Detailed_$1/$2/$3/$4');
$routes->add('reports/detailed_sales', 'Reports::date_input_sales');
$routes->add('reports/detailed_receivings', 'Reports::date_input_recv');

$routes->add('reports/specific_(:any)/(:any)/(:any)/(:any)', 'Reports::Specific_$1/$2/$3/$4');
$routes->add('reports/specific_customers', 'Reports::specific_customer_input');
$routes->add('reports/specific_employees', 'Reports::specific_employee_input');
$routes->add('reports/specific_discounts', 'Reports::specific_discount_input');
$routes->add('reports/specific_suppliers', 'Reports::specific_supplier_input');

// ═══════════════════════════════════════════════
// PRINT SHOP MODULE — Full workflow
// ═══════════════════════════════════════════════

// Dashboard & Jobs
$routes->get('printjobs', 'Printjobs::index');
$routes->get('printjobs/myjobs', 'Printjobs::myJobs');
$routes->get('printjobs/new', 'Printjobs::new');
$routes->get('printjobs/mine', 'Printjobs::mine');
$routes->get('printjobs/mine/(:num)', 'Printjobs::mine/$1');
$routes->post('printjobs/mine', 'Printjobs::saveMine');
$routes->post('printjobs/mine/(:num)', 'Printjobs::saveMine/$1');
$routes->get('printjobs/view/(:num)', 'Printjobs::view/$1');
$routes->get('printjobs/edit/(:num)', 'Printjobs::edit/$1');
$routes->post('printjobs/save', 'Printjobs::save');
$routes->post('printjobs/update_status/(:num)', 'Printjobs::updateStatus/$1');
$routes->post('printjobs/assign/(:num)', 'Printjobs::assign/$1');
$routes->post('printjobs/accept/(:num)', 'Printjobs::accept/$1');
$routes->get('printjobs/incoming', 'Printjobs::incoming');
$routes->get('printjobs/history', 'Printjobs::history');
$routes->get('printjobs/completed', 'Printjobs::completed');
$routes->get('printjobs/performance', 'Printjobs::performance');
$routes->post('printjobs/difficulty/(:num)', 'Printjobs::difficulty/$1');
$routes->post('printjobs/add_material_usage/(:num)', 'Printjobs::addMaterialUsage/$1');
$routes->post('printjobs/delete/(:num)', 'Printjobs::delete/$1');
$routes->post('printjobs/upload_file/(:num)', 'Printjobs::postUploadFile/$1');
$routes->get('printjobs/download_file/(:num)', 'Printjobs::getDownloadFile/$1');
$routes->post('printjobs/delete_file/(:num)', 'Printjobs::postDeleteFile/$1');
$routes->post('printjobs/estimate', 'Printjobs::estimate');
$routes->get('printjobs/quote', 'Printjobs::quote');
$routes->post('printjobs/quick_add/(material|machine)', 'Printjobs::quickAdd/$1');
$routes->get('printjobs/stock_search', 'Printjobs::stockSearch');
$routes->post('printjobs/take_stock', 'Printjobs::takeStock');
$routes->post('printjobs/design_request/(:num)', 'Printjobs::askForDesign/$1');
$routes->post('printjobs/design_answer/(:num)', 'Printjobs::answerDesign/$1');
$routes->get('printjobs/slip/(:num)', 'Printjobs::slip/$1');
$routes->get('printjobs/printer', 'Printjobs::printer');
$routes->get('printjobs/printer/setup', 'Printjobs::printerSetup');
$routes->post('printjobs/quick_add_client', 'Printjobs::quickAddClient');
$routes->get('printjobs/sync', 'Printjobs::sync');

// Process types (DTF / UV / Xerox / Eco-solvent) + per-channel ink rates
$routes->get('printjobs/processes', 'Printjobs::processes');
$routes->post('printjobs/save_process', 'Printjobs::saveProcess');
$routes->post('printjobs/delete_process/(:num)', 'Printjobs::deleteProcess/$1');

// Print shop economics defaults (overhead, spoilage, target margin)
$routes->get('printjobs/settings', 'Printjobs::settings');
$routes->post('printjobs/save_settings', 'Printjobs::saveSettings');

// Materials Inventory
$routes->get('printjobs/clients', 'Printjobs::clients');
$routes->post('printjobs/clients', 'Printjobs::saveClient');
$routes->post('printjobs/clients/(:num)', 'Printjobs::saveClient/$1');
$routes->get('printjobs/client_search', 'Printjobs::clientSearch');
$routes->get('printjobs/materials', 'Printjobs::materials');
$routes->post('printjobs/save_material', 'Printjobs::saveMaterial');
$routes->post('printjobs/delete_material/(:num)', 'Printjobs::deleteMaterial/$1');

// Pricing
$routes->get('printjobs/pricing', 'Printjobs::pricing');
$routes->post('printjobs/save_pricing', 'Printjobs::savePricing');
$routes->post('printjobs/save_rounding', 'Printjobs::saveRounding');
$routes->post('printjobs/delete_pricing/(:num)', 'Printjobs::deletePricing/$1');

// ═══════════════════════════════════════════════
// PRINT MACHINES MANAGEMENT
// ═══════════════════════════════════════════════
$routes->get('machines', 'Machines::index');
$routes->get('machines/new', 'Machines::new');
$routes->get('machines/edit/(:num)', 'Machines::edit/$1');
$routes->post('machines/save', 'Machines::save');
$routes->post('machines/delete/(:num)', 'Machines::delete/$1');
$routes->get('machines/json', 'Machines::json');

// ═══════════════════════════════════════════════
// ROLES (role-based access control)
// ═══════════════════════════════════════════════
$routes->get('roles', 'Roles::getIndex');
$routes->get('roles/new', 'Roles::getView');
$routes->get('roles/edit/(:num)', 'Roles::getView/$1');
$routes->post('roles/save', 'Roles::postSave');
$routes->post('roles/save/(:num)', 'Roles::postSave/$1');
$routes->post('roles/delete/(:num)', 'Roles::postDelete/$1');
$routes->get('roles/permissions/(:num)', 'Roles::getPermissions/$1');

// ═══════════════════════════════════════════════
// EMPLOYEE LEAVE TRACKING
// ═══════════════════════════════════════════════
$routes->get('leave', 'Leave::getIndex');
$routes->post('leave/save', 'Leave::postSave');
$routes->post('leave/save/(:num)', 'Leave::postSave/$1');
$routes->post('leave/apply', 'Leave::postApply');
$routes->post('leave/approve/(:num)', 'Leave::postApprove/$1');
$routes->post('leave/reject/(:num)', 'Leave::postReject/$1');
$routes->post('leave/delete/(:num)', 'Leave::postDelete/$1');

// ═══════════════════════════════════════════════
// ZIMRA FISCALISATION
// ═══════════════════════════════════════════════
$routes->get('zimra', 'Zimra::getIndex');
$routes->post('zimra/save_settings', 'Zimra::postSaveSettings');
$routes->post('zimra/register_device', 'Zimra::postRegisterDevice');
$routes->post('zimra/use_certificate', 'Zimra::postUseCertificate');
$routes->post('zimra/refresh', 'Zimra::postRefresh');
$routes->post('zimra/open_day', 'Zimra::postOpenDay');
$routes->post('zimra/close_day', 'Zimra::postCloseDay');
$routes->post('zimra/retry_pending', 'Zimra::postRetryPending');
$routes->post('zimra/original_sale', 'Zimra::postOriginalSale');

// ═══════════════════════════════════════════════
// LAYBY / INSTALLMENT MODULE
// ═══════════════════════════════════════════════
$routes->get('laybys', 'Laybys::index');
$routes->get('laybys/new', 'Laybys::new');
$routes->get('laybys/items', 'Laybys::items');
$routes->get('laybys/history/(:num)', 'Laybys::history/$1');
$routes->get('laybys/view/(:num)', 'Laybys::view/$1');
$routes->get('laybys/voucher/(:num)', 'Laybys::voucher/$1');
$routes->get('laybys/edit/(:num)', 'Laybys::edit/$1');
$routes->post('laybys/save', 'Laybys::save');
$routes->post('laybys/pay/(:num)', 'Laybys::pay/$1');
$routes->post('laybys/cancel/(:num)', 'Laybys::cancel/$1');
$routes->post('laybys/remind/(:num)', 'Laybys::remind/$1');
$routes->post('laybys/remind_late', 'Laybys::remindLate');
$routes->post('laybys/mark_signed/(:num)', 'Laybys::markSigned/$1');

// ═══════════════════════════════════════════════
// WEBHOOK HUB — connects OSPOS to external systems
// ═══════════════════════════════════════════════
// WhatsApp Cloud API
$routes->get('webhook/whatsapp', 'Webhook::whatsappVerify');
$routes->post('webhook/whatsapp', 'Webhook::whatsappCallback');

// Background print-job sync trigger (local-only, called by the Electron main process)
$routes->get('webhook/beamlink/pull-jobs', 'Webhook::pullPrintJobs');

// Payment gateways
$routes->post('webhook/pesepay', 'Webhook::pesepayCallback');
$routes->post('webhook/ecocash', 'Webhook::ecocashCallback');
$routes->post('webhook/paynow', 'Webhook::paynowCallback');
$routes->post('sales/initiate_ecocash', 'Sales::postInitiateEcocash');
$routes->get('sales/check_ecocash/(:alphanum)', 'Sales::getCheckEcocashStatus/$1');

// Till -> print shop hand-off
$routes->post('sales/send_to_printing', 'Sales::postSendToPrinting');
$routes->get('sales/print_queue', 'Sales::getPrintQueue');
$routes->post('sales/print_difficulty/(:num)', 'Sales::postPrintDifficulty/$1');
$routes->get('sales/print_people', 'Sales::getPrintPeople');
$routes->get('sales/print_quote', 'Sales::getPrintQuote');
$routes->post('sales/print_collected/(:num)', 'Sales::postPrintCollected/$1');
$routes->post('sales/print_pay', 'Sales::postPrintPay');
$routes->post('sales/print_design/(:num)', 'Sales::postPrintDesign/$1');

// ═══════════════════════════════════════════════
// SALES / POS REGISTER
// ═══════════════════════════════════════════════
// NOTE: autoRoute is on, but CI4 disables auto-routing for a whole
// controller once ANY explicit route references it (see the ecocash routes
// above) — so every action Sales needs must be listed here explicitly, or
// it 404s even though the method exists.
$routes->get('sales', 'Sales::getIndex');
$routes->get('sales/manage', 'Sales::getManage');
$routes->get('sales/row/(:num)', 'Sales::getRow/$1');
$routes->get('sales/search', 'Sales::getSearch');
$routes->get('sales/itemSearch', 'Sales::getItemSearch');
$routes->post('sales/selectCustomer', 'Sales::postSelectCustomer');
$routes->post('sales/changeMode', 'Sales::postChangeMode');
$routes->post('sales/setComment', 'Sales::postSetComment');
$routes->post('sales/setInvoiceNumber', 'Sales::postSetInvoiceNumber');
$routes->post('sales/setPaymentType', 'Sales::postSetPaymentType');
$routes->post('sales/setPrintAfterSale', 'Sales::postSetPrintAfterSale');
$routes->post('sales/setPriceWorkOrders', 'Sales::postSetPriceWorkOrders');
$routes->post('sales/setEmailReceipt', 'Sales::postSetEmailReceipt');
$routes->post('sales/addPayment', 'Sales::postAddPayment');
$routes->post('sales/deletePayment/(:any)', 'Sales::getDeletePayment/$1');
$routes->post('sales/add', 'Sales::postAdd');
$routes->post('sales/editItem/(:any)', 'Sales::postEditItem/$1');
$routes->post('sales/setFiscal/(:num)', 'Sales::postSetFiscal/$1');
$routes->post('sales/returnFrom', 'Sales::postReturnFrom');
$routes->post('sales/setReturn', 'Sales::postSetReturn');
$routes->post('sales/setRestock/(:num)', 'Sales::postSetRestock/$1');
$routes->post('sales/deleteItem/(:any)', 'Sales::getDeleteItem/$1');
$routes->post('sales/removeCustomer', 'Sales::getRemoveCustomer');
$routes->post('sales/complete', 'Sales::postComplete');
$routes->get('sales/sendPdf/(:num)', 'Sales::getSendPdf/$1');
$routes->get('sales/sendPdf/(:num)/(:any)', 'Sales::getSendPdf/$1/$2');
$routes->get('sales/sendReceipt/(:num)', 'Sales::getSendReceipt/$1');
$routes->get('sales/receipt/(:num)', 'Sales::getReceipt/$1');
$routes->get('sales/testReceipt', 'Sales::getTestReceipt');
$routes->get('sales/reprint_last', 'Sales::getReprintLast');
$routes->get('sales/invoice/(:num)', 'Sales::getInvoice/$1');
$routes->get('sales/voucher/(:num)', 'Sales::getVoucher/$1');
$routes->post('sales/payAccount', 'Sales::postPayAccount');
$routes->get('sales/accountVoucher/(:num)', 'Sales::getAccountVoucher/$1');
$routes->get('sales/edit/(:num)', 'Sales::getEdit/$1');
$routes->post('sales/save', 'Sales::postSave');
$routes->post('sales/save/(:num)', 'Sales::postSave/$1');
$routes->post('sales/delete', 'Sales::postDelete');
$routes->post('sales/cancel', 'Sales::postCancel');
$routes->get('sales/discardsuspendedsale', 'Sales::getDiscardSuspendedSale');
$routes->get('sales/discard_suspended_sale', 'Sales::getDiscardSuspendedSale');
$routes->post('sales/suspend', 'Sales::postSuspend');
$routes->get('sales/suspended', 'Sales::getSuspended');
$routes->post('sales/unsuspend', 'Sales::postUnsuspend');
$routes->get('sales/salesKeyboardHelp', 'Sales::getSalesKeyboardHelp');
$routes->post('sales/checkInvoiceNumber', 'Sales::postCheckInvoiceNumber');
$routes->post('sales/changeItemNumber', 'Sales::postChangeItemNumber');
$routes->post('sales/changeItemName', 'Sales::postChangeItemName');
$routes->post('sales/changeItemDescription', 'Sales::postChangeItemDescription');

// BeamLink ERP (bidirectional sync)
$routes->post('webhook/beamlink', 'Webhook::beamlinkCallback');

// Fusertech clone on Vercel
$routes->post('webhook/fusertech', 'Webhook::fusertechCallback');

// ═══════════════════════════════════════════════
// NOTIFICATIONS (push + SSE)
// ═══════════════════════════════════════════════
$routes->get('notifications', 'Notifications::index');
$routes->get('notifications/unread_count', 'Notifications::unread_count');
$routes->get('notifications/stream', 'Notifications::stream');
$routes->post('notifications/read/(:num)', 'Notifications::read/$1');
$routes->post('notifications/read_all', 'Notifications::read_all');

// ═══════════════════════════════════════════════
// PRINTER & TERMINAL CONFIGURATION
// ═══════════════════════════════════════════════
$routes->get('config/printer', 'Printer_config::index');
$routes->get('config/printer/setup', 'Printer_config::setup');
$routes->post('config/printer/save', 'Printer_config::save');

// ═══════════════════════════════════════════════
// BRANCHES AND SYNC
// ═══════════════════════════════════════════════
$routes->get('branches', 'Branches::index');
$routes->get('branches/new', 'Branches::form');
$routes->get('branches/edit/(:num)', 'Branches::form/$1');
$routes->post('branches/save', 'Branches::save');
$routes->post('branches/save/(:num)', 'Branches::save/$1');
$routes->get('branches/view/(:num)', 'Branches::show/$1');
$routes->post('branches/key/(:num)', 'Branches::key/$1');
$routes->get('branches/setup', 'Branches::setup');
$routes->post('branches/setup', 'Branches::saveSetup');
$routes->post('branches/sync', 'Branches::syncNow');
$routes->post('branches/retry', 'Branches::retryFailed');
$routes->post('branches/test_server', 'Branches::testServer');
$routes->post('branches/devices/door', 'Branches::door');
$routes->post('branches/devices/(:num)', 'Branches::answerDevice/$1');
$routes->post('branches/copy_stock', 'Branches::copyStock');
$routes->get('branches/webhooks', 'Branches::webhooks');
$routes->post('branches/webhooks', 'Branches::addWebhook');
$routes->post('branches/webhooks/test/(:num)', 'Branches::testWebhook/$1');
$routes->post('branches/webhooks/delete/(:num)', 'Branches::deleteWebhook/$1');
$routes->get('branches/reports', 'Branches::reports');
$routes->get('branches/stock', 'Branches::stock');
$routes->get('branches/records', 'Branches::records');
$routes->get('branches/transfers', 'Branches::transfers');
$routes->get('branches/transfers/new', 'Branches::newTransfer');
$routes->get('branches/transfers/items', 'Branches::transferItems');
$routes->post('branches/transfers/send', 'Branches::sendTransfer');
$routes->get('branches/transfers/([0-9a-f-]{36})', 'Branches::transfer/$1');
$routes->post('branches/transfers/([0-9a-f-]{36})', 'Branches::receiveTransfer/$1');
// Called by branch installs, authenticated by their connection key.
$routes->post('api/sync/register', 'Sync_api::register');
$routes->post('api/sync/exchange', 'Sync_api::exchange');
$routes->get('api/sync/catalogue', 'Sync_api::catalogue');
$routes->get('api/sync/job', 'Sync_api::job');
$routes->post('api/sync/file', 'Sync_api::putFile');
$routes->get('api/sync/file', 'Sync_api::getFile');
$routes->get('api/sync/health', 'Sync_api::health');
