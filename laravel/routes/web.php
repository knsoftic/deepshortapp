<?php

use App\Http\Controllers\Admin\AssetController;
use App\Http\Controllers\Admin\AiSettingsController;
use App\Http\Controllers\Admin\BackupController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\ChatController as AdminChatController;
use App\Http\Controllers\Admin\NotificationController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DeviceRequestController;
use App\Http\Controllers\Admin\PaymentController as AdminPaymentController;
use App\Http\Controllers\Admin\PaymentSettingsController;
use App\Http\Controllers\Admin\PlanController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\TemplateController as AdminTemplateController;
use App\Http\Controllers\Admin\TemplateImageController;
use App\Http\Controllers\Admin\TemplateTransferController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Auth\DeviceLockController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Chat\ChatController;
use App\Http\Controllers\Dashboard\AccountController;
use App\Http\Controllers\Dashboard\PageController;
use App\Http\Controllers\Payments\CheckoutController;
use App\Http\Controllers\Payments\GatewayCallbackController;
use App\Http\Controllers\NotificationController as UserNotificationController;
use App\Http\Controllers\Studio\DesignController;
use App\Http\Controllers\Studio\TemplateController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Guest pages: login, register, device lock
|--------------------------------------------------------------------------
*/

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:30,1,login.store')->name('login.store');

    Route::get('/register', [RegisterController::class, 'show'])->name('register');
    Route::post('/register', [RegisterController::class, 'store'])->middleware('throttle:10,1,register.store')->name('register.store');

    Route::get('/device-locked', [DeviceLockController::class, 'show'])->name('device.locked');
    Route::post('/device-locked', [DeviceLockController::class, 'store'])->middleware('throttle:5,1,device.request')->name('device.request');
    Route::post('/device-locked/transfer/gateway', [\App\Http\Controllers\Auth\DeviceTransferController::class, 'gateway'])->middleware('throttle:6,1,device.transfer.gateway')->name('device.transfer.gateway');
    Route::post('/device-locked/transfer/manual', [\App\Http\Controllers\Auth\DeviceTransferController::class, 'manual'])->middleware('throttle:6,1,device.transfer.manual')->name('device.transfer.manual');
    Route::post('/device-locked/transfer/check', [\App\Http\Controllers\Auth\DeviceTransferController::class, 'check'])->middleware('throttle:10,1,device.transfer.check')->name('device.transfer.check');
});

/*
|--------------------------------------------------------------------------
| Signed-in app (bound device + single active session only)
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'device.session'])->group(function () {
    Route::get('/', [PageController::class, 'home'])->name('home');
    Route::get('/plans', [PageController::class, 'plans'])->name('plans');

    // Buying a plan: gateway or manual transfer with a receipt
    Route::controller(CheckoutController::class)->group(function () {
        Route::get('/plans/{plan:slug}/pay', 'show')->name('checkout');
        Route::post('/plans/{plan:slug}/pay/gateway', 'gateway')->middleware('throttle:6,1,checkout.gateway')->name('checkout.gateway');
        Route::post('/plans/{plan:slug}/pay/manual', 'manual')->middleware('throttle:6,1,checkout.manual')->name('checkout.manual');
        Route::get('/payments/{payment}', 'payment')->name('payments.show');
        Route::post('/payments/{payment}/check', 'check')->middleware('throttle:6,1,payments.check')->name('payments.check');
        Route::post('/payments/{payment}/transaction', 'transaction')->middleware('throttle:5,1,payments.transaction')->name('payments.transaction');
        Route::get('/payments/{payment}/proof.jpg', 'proof')->name('payments.proof');
    });

    // Templates: browse, fill in, preview, generate
    Route::get('/templates', [TemplateController::class, 'index'])->name('templates');
    Route::get('/t/{slug}', [TemplateController::class, 'show'])->name('studio.show');
    Route::post('/t/{slug}/preview', [TemplateController::class, 'preview'])->middleware('throttle:60,1,studio.preview')->name('studio.preview');
    Route::post('/t/{slug}/options', [TemplateController::class, 'options'])->middleware('throttle:10,1,studio.options')->name('studio.options');
    Route::post('/t/{slug}/generate', [TemplateController::class, 'generate'])->middleware('throttle:12,1,studio.generate')->name('studio.generate');
    Route::post('/photos', [TemplateController::class, 'photo'])->middleware('throttle:20,1,studio.photo')->name('studio.photo');
    Route::get('/category-images/{category}', \App\Http\Controllers\CategoryImageController::class)->middleware('throttle:300,1,category.image')->name('category.image');
    Route::get('/thumbs/{template}.png', [TemplateController::class, 'thumb'])->middleware('throttle:300,1,templates.thumb')->name('templates.thumb');

    // My designs (private files, owner only)
    Route::get('/designs', [DesignController::class, 'index'])->name('designs');
    Route::get('/designs/{design}/image', [DesignController::class, 'image'])->name('designs.image');
    Route::get('/designs/{design}/download', [DesignController::class, 'download'])->name('designs.download');
    Route::delete('/designs/{design}', [DesignController::class, 'destroy'])->name('designs.destroy');

    Route::get('/account', [AccountController::class, 'show'])->name('account');
    Route::put('/account/profile', [AccountController::class, 'updateProfile'])->name('account.profile');
    Route::put('/account/theme', [AccountController::class, 'updateTheme'])->name('account.theme');
    Route::put('/account/password', [AccountController::class, 'updatePassword'])->middleware('throttle:6,1,account.password')->name('account.password');

    // Live chat with support
    Route::get('/chat', [ChatController::class, 'show'])->name('chat');
    Route::get('/chat/messages', [ChatController::class, 'messages'])->middleware('throttle:40,1,chat.messages')->name('chat.messages');
    Route::post('/chat', [ChatController::class, 'store'])->middleware('throttle:15,1,chat.store')->name('chat.store');
    Route::get('/chat/files/{message}', [ChatController::class, 'file'])->middleware('throttle:240,1,chat.file')->name('chat.file');

    // Notifications: the in-app list and turning them on for this phone
    Route::get('/notifications', [UserNotificationController::class, 'index'])->name('notifications');
    Route::post('/notifications/subscribe', [UserNotificationController::class, 'subscribe'])->middleware('throttle:10,1,notifications.subscribe')->name('notifications.subscribe');
    Route::post('/notifications/{notice}/dismiss', [UserNotificationController::class, 'dismiss'])->middleware('throttle:30,1,notifications.dismiss')->name('notifications.dismiss');

    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
});

/*
|--------------------------------------------------------------------------
| Admin panel (admins only; everyone else gets a 404)
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'device.session', 'admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

    Route::controller(UserController::class)->group(function () {
        Route::get('/users', 'index')->name('users.index');
        Route::get('/users/{user}', 'show')->name('users.show');
        Route::post('/users/{user}/subscription', 'grant')->name('users.grant');
        Route::post('/users/{user}/subscription/timed', 'grantTimed')->middleware('throttle:30,1,admin.users.grant-timed')->name('users.grant-timed');
        Route::delete('/users/{user}/subscription', 'cancel')->name('users.cancel');
        Route::post('/users/{user}/device-reset', 'resetDevice')->name('users.device-reset');
        Route::post('/users/{user}/status', 'status')->name('users.status');
        Route::post('/users/{user}/role', 'role')->name('users.role');
        Route::get('/admins', 'admins')->name('admins');
        Route::post('/admins', 'addAdmin')->middleware('throttle:10,1,admin.admins.store')->name('admins.store');
    });

    Route::controller(DeviceRequestController::class)->group(function () {
        Route::get('/devices', 'index')->name('devices.index');
        Route::post('/devices/{deviceRequest}/approve', 'approve')->name('devices.approve');
        Route::post('/devices/{deviceRequest}/reject', 'reject')->name('devices.reject');
        Route::delete('/users/{user}/devices/{device}', 'remove')->name('devices.remove');
    });

    Route::controller(CategoryController::class)->group(function () {
        Route::get('/categories', 'index')->name('categories.index');
        Route::post('/categories', 'store')->name('categories.store');
        Route::put('/categories/{category}', 'update')->name('categories.update');
        Route::delete('/categories/{category}', 'destroy')->name('categories.destroy');
    });

    Route::controller(AssetController::class)->group(function () {
        Route::get('/assets', 'index')->name('assets.index');
        Route::get('/assets/list', 'list')->name('assets.list');
        Route::post('/assets', 'store')->middleware('throttle:30,1,admin.assets.store')->name('assets.store');
        Route::put('/assets/{asset}', 'update')->name('assets.update');
        Route::delete('/assets/{asset}', 'destroy')->name('assets.destroy');
        Route::get('/assets/{asset}/file', 'file')->name('assets.file');
        Route::get('/assets/{asset}/font.png', 'fontPreview')->name('assets.font');
        Route::get('/kit.json', 'kitThumbs')->name('kit.thumbs');
        Route::get('/kit/{name}.png', 'kit')->where('name', '[a-z0-9-]+')->name('kit');
    });

    Route::controller(PlanController::class)->group(function () {
        Route::get('/plans', 'index')->name('plans.index');
        Route::get('/plans/new', 'create')->name('plans.create');
        Route::post('/plans', 'store')->name('plans.store');
        Route::get('/plans/{plan}', 'edit')->name('plans.edit');
        Route::put('/plans/{plan}', 'update')->name('plans.update');
        Route::delete('/plans/{plan}', 'destroy')->name('plans.destroy');
    });

    Route::controller(AdminPaymentController::class)->group(function () {
        Route::get('/payments', 'index')->name('payments.index');
        Route::get('/payments/{payment}', 'show')->name('payments.show');
        Route::post('/payments/{payment}/approve', 'approve')->name('payments.approve');
        Route::post('/payments/{payment}/reject', 'reject')->name('payments.reject');
        Route::post('/payments/{payment}/check', 'check')->middleware('throttle:10,1,admin.payments.check')->name('payments.check');
    });

    Route::controller(AdminChatController::class)->group(function () {
        Route::get('/chat', 'index')->name('chat.index');
        Route::get('/chat/files/{message}', 'file')->middleware('throttle:240,1,admin.chat.file')->name('chat.file');
        Route::post('/chat/clear', 'clear')->middleware('throttle:5,1,admin.chat.clear')->name('chat.clear');
        Route::get('/chat/{user}', 'show')->name('chat.show');
        Route::get('/chat/{user}/messages', 'messages')->middleware('throttle:60,1,admin.chat.messages')->name('chat.messages');
        Route::post('/chat/{user}', 'store')->middleware('throttle:30,1,admin.chat.store')->name('chat.store');
    });

    Route::controller(NotificationController::class)->group(function () {
        Route::get('/notifications', 'index')->name('notifications');
        Route::get('/notifications/pending', 'pending')->middleware('throttle:60,1,admin.notifications.pending')->name('notifications.pending');
        Route::get('/alerts/live', 'live')->middleware('throttle:30,1,admin.alerts.live')->name('alerts.live');
        Route::post('/notifications/send', 'send')->middleware('throttle:6,1,admin.notifications.send')->name('notifications.send');
        Route::post('/notifications/test', 'test')->middleware('throttle:5,1,admin.notifications.test')->name('notifications.test');
        Route::delete('/notifications/{subscription}', 'unsubscribe')->name('notifications.unsubscribe');
    });

    Route::get('/ai-settings', [AiSettingsController::class, 'edit'])->name('ai-settings.edit');
    Route::put('/ai-settings', [AiSettingsController::class, 'update'])->name('ai-settings.update');
    Route::post('/ai-settings/test', [AiSettingsController::class, 'test'])->middleware('throttle:6,1,admin.ai-settings.test')->name('ai-settings.test');

    Route::get('/payment-settings', [PaymentSettingsController::class, 'edit'])->name('payment-settings.edit');
    Route::put('/payment-settings', [PaymentSettingsController::class, 'update'])->name('payment-settings.update');
    Route::post('/payment-settings/test', [PaymentSettingsController::class, 'test'])->middleware('throttle:6,1,admin.payment-settings.test')->name('payment-settings.test');

    Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');

    // Database backups: main admin only (checked in the controller)
    Route::controller(BackupController::class)->group(function () {
        $backup = 'deepshot-(db-[0-9-]+(-manual)?\.sql\.gz|files-[0-9-]+(-manual)?\.zip)';
        Route::get('/backups', 'index')->name('backups.index');
        Route::put('/backups/settings', 'settings')->name('backups.settings');
        Route::post('/backups', 'store')->middleware('throttle:3,1,admin.backups.store')->name('backups.store');
        Route::post('/backups/files', 'storeFiles')->middleware('throttle:2,1,admin.backups.files')->name('backups.files');
        Route::put('/backups/offsite', 'offsite')->middleware('throttle:10,1,admin.backups.offsite')->name('backups.offsite');
        Route::post('/backups/offsite/test', 'offsiteTest')->middleware('throttle:5,1,admin.backups.offsite-test')->name('backups.offsite-test');
        Route::get('/backups/{name}', 'download')->where('name', $backup)->middleware('throttle:20,1,admin.backups.download')->name('backups.download');
        Route::delete('/backups', 'destroyMany')->middleware('throttle:30,1,admin.backups.destroy-many')->name('backups.destroy-many');
        Route::delete('/backups/{name}', 'destroy')->where('name', $backup)->middleware('throttle:30,1,admin.backups.destroy')->name('backups.destroy');
    });
    Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');

    Route::controller(TemplateTransferController::class)->group(function () {
        Route::get('/templates/export', 'exportAll')->name('templates.export-all');
        Route::post('/templates/import', 'import')->middleware('throttle:10,1,admin.templates.import')->name('templates.import');
        Route::post('/templates/bulk', 'bulk')->middleware('throttle:30,1,admin.templates.bulk')->name('templates.bulk');
        Route::get('/templates/{template}/export', 'export')->name('templates.export');
    });

    Route::get('/fonts/google', [\App\Http\Controllers\Admin\FontController::class, 'google'])->name('fonts.google');
    Route::post('/fonts/google', [\App\Http\Controllers\Admin\FontController::class, 'add'])->middleware('throttle:60,1,admin.fonts.add')->name('fonts.add');
    Route::get('/templates/from-image', [TemplateImageController::class, 'create'])->name('templates.from-image');
    Route::post('/templates/from-image', [TemplateImageController::class, 'store'])->middleware('throttle:20,1,admin.templates.from-image.store')->name('templates.from-image.store');

    Route::controller(AdminTemplateController::class)->group(function () {
        Route::get('/templates', 'index')->name('templates.index');
        Route::get('/templates/{template}/versions', 'versions')->name('templates.versions');
        Route::get('/templates/{template}/versions/{version}', 'version')->name('templates.version');
        Route::post('/palette', 'savePalette')->name('palette');
        Route::post('/brand-fonts', 'saveBrandFonts')->name('brand-fonts');
        Route::post('/saved-inputs', 'saveSavedInputs')->name('saved-inputs');
        Route::get('/templates/create', 'create')->name('templates.create');
        Route::post('/templates', 'store')->name('templates.store');
        Route::post('/templates/reorder', 'reorder')->name('templates.reorder');
        Route::get('/templates/{template}/edit', 'edit')->name('templates.edit');
        Route::put('/templates/{template}', 'update')->name('templates.update');
        Route::post('/templates/{template}/preview', 'preview')->middleware('throttle:300,1,admin.templates.preview')->name('templates.preview');
        Route::post('/templates/{template}/variant', 'variant')->name('templates.variant');
        Route::post('/templates/{template}/cover', 'cover')->middleware('throttle:60,1,admin.templates.cover')->name('templates.cover');
        Route::post('/templates/{template}/duplicate', 'duplicate')->name('templates.duplicate');
        Route::get('/templates/{template}/details', 'details')->name('templates.details');
        Route::put('/templates/{template}/details', 'saveDetails')->middleware('throttle:60,1,admin.templates.details')->name('templates.details.save');
        Route::post('/templates/{template}/move', 'moveVariant')->middleware('throttle:120,1,admin.templates.move')->name('templates.move');
        Route::post('/templates/{template}/publish', 'publish')->name('templates.publish');
        Route::delete('/templates/{template}', 'destroy')->name('templates.destroy');
        Route::get('/templates/{template}/thumb.png', 'thumb')->name('templates.thumb');
    });
});

/*
|--------------------------------------------------------------------------
| Payment gateway callback (server to server; checked by IP and signature)
|--------------------------------------------------------------------------
*/

// The phone asks what to show after a push (proves itself with its subscription secret)
Route::post('/push/pending', [UserNotificationController::class, 'pending'])->middleware('throttle:60,1,push.pending')->name('push.pending');
Route::get('/notice-images/{name}', [UserNotificationController::class, 'image'])->where('name', '[A-Za-z0-9]{32}\.jpg')->middleware('throttle:240,1,notice.image')->name('notice.image');

Route::post('/payments/haoxpay/notify', GatewayCallbackController::class)->middleware('throttle:120,1,payments.notify')->name('payments.notify');
