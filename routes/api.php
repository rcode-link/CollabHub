<?php

use App\Events\EditorCollabEvent;
use App\Http\Controllers\BillingItemController;
use App\Http\Controllers\BoardController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\ChatMessageController;
use App\Http\Controllers\CollaborationController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\CompanyUsersController;
use App\Http\Controllers\CurrencyController;
use App\Http\Controllers\CustomerCompanyController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\FileController;
use App\Http\Controllers\ForgotPasswordController;
use App\Http\Controllers\InvitationsController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\InvoiceDataController;
use App\Http\Controllers\InvoiceItemController;
use App\Http\Controllers\LinkPreviewController;
use App\Http\Controllers\LoginController;
use App\Http\Controllers\MediaProxyController;
use App\Http\Controllers\MessageReactionController;
use App\Http\Controllers\PasskeyController;
use App\Http\Controllers\PasskeyLoginController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\PusherController;
use App\Http\Controllers\PushNotificationController;
use App\Http\Controllers\RegisterController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ResetPasswordController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\ShareBoardController;
use App\Http\Controllers\SprintController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\TaskRelationController;
use App\Http\Controllers\TaskStatusesController;
use App\Http\Controllers\TaskTypeController;
use App\Http\Controllers\TimeSheetController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VacationGroupController;
use App\Http\Controllers\VacationGroupUserController;
use App\Http\Controllers\VacationRequestController;
use App\Http\Controllers\VacationStatsController;
use App\Http\Controllers\VideoCallController;
use App\Http\Controllers\WebhookController;
use App\Http\Controllers\WebhookIngestController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/
// Public: read-only access to a shared document via share token
Route::get('/shared/d/{token}', [FileController::class, 'showShared'])->name('api.shared.document');

// Public: read-only access to a shared board via share token
Route::get('/shared/b/{token}', [BoardController::class, 'showShared'])->name('api.shared.board');

Route::middleware(['auth:sanctum'])->group(function () {

    Route::get('/user/passkeys', [PasskeyController::class, 'index'])->name('api.passkeys.index');
    Route::get('/user/passkeys/options', [PasskeyController::class, 'options'])->name('api.passkeys.options');
    Route::post('/user/passkeys', [PasskeyController::class, 'store'])->name('api.passkeys.store');
    Route::delete('/user/passkeys/{passkey}', [PasskeyController::class, 'destroy'])->name('api.passkeys.destroy');

    // ntfy push notification config for mobile apps
    Route::get('/ntfy/config', function () {
        $user = auth()->user();

        return response()->json([
            'enabled' => (bool) config('services.ntfy.enabled'),
            'server' => config('services.ntfy.public_url', config('services.ntfy.url')),
            'topic' => \App\Service\NtfyService::topicForUser($user->id),
        ]);
    })->name('api.ntfy.config');

    Route::apiResource('/push-notification', PushNotificationController::class);
    Route::post('/link-preview', [LinkPreviewController::class, 'fetch']);

    Route::apiResource('/share/board/', ShareBoardController::class);
    Route::prefix('reports')->group(function () {
        Route::get('/time-tracking', [ReportController::class, 'timeTracking'])->name('api.reports.timeTracking');
        Route::get('/project-overview', [ReportController::class, 'projectOverview'])->name('api.reports.projectOverview');
        Route::get('/team-workload', [ReportController::class, 'teamWorkload'])->name('api.reports.teamWorkload');
        Route::get('/invoice-summary', [ReportController::class, 'invoiceSummary'])->name('api.reports.invoiceSummary');
    });

    Route::get('/user', [ProfileController::class, 'view'])->name('api.view');
    Route::put('/user', [ProfileController::class, 'update'])->name('api.update');
    Route::get('/dashboard/messages', [DashboardController::class, 'unreadMessages'])->name('api.unreadMessages');
    Route::get('/dashboard/tasks', [DashboardController::class, 'openTasks'])->name('api.openTasks');
    Route::get('/get-organization-keys', [CompanyController::class, 'getKeys'])->name('api.getKeys');
    Route::post('/user/update-profile-picture', [ProfileController::class, 'updateProfilePicture'])->name('api.updateProfilePicture');
    Route::get('/permissions/my', [PermissionController::class, 'myPermissions'])->name('api.myPermissions');
    Route::apiResource('/permissions', PermissionController::class);
    Route::apiResource('/companies', CompanyController::class);
    Route::post('/companies/{company}', [CompanyController::class, 'update'])->name('api.companies.update');
    Route::get('/company/users/{company}', [CompanyUsersController::class, 'index'])->name('api.index');
    Route::post('/company/users/invite', [CompanyUsersController::class, 'invite'])->name('api.invite');
    Route::apiResource('/company/invite', InvitationsController::class);
    Route::get('/chats/number-of-unread-messages', [ChatController::class, 'getNumberOfUnreadMessages'])->name('api.getNumberOfUnreadMessages');
    Route::get('/chats/muted', [ChatController::class, 'mutedChats'])->name('api.chats.muted');
    Route::post('/chats/{chat}/mute', [ChatController::class, 'mute'])->name('api.chats.mute');
    Route::delete('/chats/{chat}/mute', [ChatController::class, 'unmute'])->name('api.chats.unmute');
    Route::get('/chats/{chat}/messages', [ChatMessageController::class, 'index'])->name('api.messages.index');
    Route::get('/chats/{chat}/messages/search', [ChatMessageController::class, 'search'])->name('api.messages.search');
    Route::post('/chats/{chat}/message', [ChatMessageController::class, 'store'])->name('api.messages.store');
    Route::delete('/messages/{id}', [ChatMessageController::class, 'destroy'])->name('api.messages.destroy');
    Route::post('/video-call/{chat}/start', [VideoCallController::class, 'startVideoCall'])->name('api.startVideoCall');
    Route::get('/video-call/{slug}/requests', [VideoCallController::class, 'listPendingRequests'])->name('api.videoCall.listRequests');
    Route::put('/video-call/{slug}/request/{id}/approve', [VideoCallController::class, 'approveRequest'])->name('api.videoCall.approveRequest');
    Route::put('/video-call/{slug}/request/{id}/deny', [VideoCallController::class, 'denyRequest'])->name('api.videoCall.denyRequest');
    Route::apiResource('/messages/reactions', MessageReactionController::class);
    Route::get('/chats/{chat}/users', [ChatController::class, 'users'])->name('api.chats.users');
    Route::apiResource('/chats', ChatController::class);
    Route::apiResource('/webhooks', WebhookController::class)->only(['store', 'show', 'update', 'destroy']);
    Route::post('/webhooks/{webhook}/regenerate-token', [WebhookController::class, 'regenerateToken'])->name('api.webhooks.regenerateToken');
    Route::apiResource('/projects', ProjectController::class);
    Route::apiResource('/task-types', TaskTypeController::class);
    Route::get('/task/load/{task}/relations/', [TaskController::class, 'getRelations'])->name('api.getRelations');
    Route::apiResource('/task/relations', TaskRelationController::class);
    Route::put('/sprint/tasks', [TaskController::class, 'addTaskToSprint'])->name('api.addTaskToSprint');
    Route::delete('/sprint/tasks', [TaskController::class, 'removeFromSPrint'])->name('api.removeFromSPrint');
    Route::get('/sprint/tasks', [TaskController::class, 'tasksForSprint'])->name('api.tasksForSprint');
    Route::put('/tasks/change-status', [TaskController::class, 'changeTaskStatus'])->name('api.changeTaskStatus');
    Route::get('/tasks/search', [TaskController::class, 'search'])->name('api.search');
    Route::post('/tasks/{task_id}/subscription', [TaskController::class, 'subscribe'])->name('api.tasks.subscribe');
    Route::delete('/tasks/{task_id}/subscription', [TaskController::class, 'unsubscribe'])->name('api.tasks.unsubscribe');
    Route::apiResource('/tasks', TaskController::class);
    Route::apiResource('/tasks-statuses', TaskStatusesController::class);
    Route::get('/users/project', [ProjectController::class, 'getProjectUsers'])->name('api.getProjectUsers');
    Route::post('/boards/{board}/share', [BoardController::class, 'share'])->name('api.boards.share');
    Route::delete('/boards/{board}/share', [BoardController::class, 'unshare'])->name('api.boards.unshare');
    Route::apiResource('/boards', BoardController::class);
    Route::put('/sprints/{sprint}/activate', [SprintController::class, 'activate'])->name('api.activate');
    Route::apiResource('/sprints', SprintController::class);
    Route::post('/file-to-pdf', [FileController::class, 'exportPDF'])->name('api.toPdf');
    Route::post('/files/{file}/export-pdf', [FileController::class, 'exportAsPdf'])->name('api.files.exportPdf');
    Route::post('/files/{file}/chat', [FileController::class, 'chat'])->name('api.files.chat');
    Route::post('/files/{file}/share', [FileController::class, 'share'])->name('api.files.share');
    Route::delete('/files/{file}/share', [FileController::class, 'unshare'])->name('api.files.unshare');
    Route::apiResource('/files', FileController::class);
    Route::get('/media/{media}', [MediaProxyController::class, 'show'])->name('api.media.show');
    Route::post('/editor/files', [\App\Http\Controllers\EditorFileController::class, 'store'])->name('api.editor.files.store');
    Route::get('/editor/files/{path}', [\App\Http\Controllers\EditorFileController::class, 'show'])->where('path', '.*')->name('api.editor.files.show');
    // Legacy alias — kept for backwards compatibility
    Route::post('/editor/images', [\App\Http\Controllers\EditorFileController::class, 'store'])->name('api.editor.images.store');
    Route::post('/editor/drawio', [\App\Http\Controllers\DrawioImageController::class, 'store'])->name('api.editor.drawio.store');
    Route::get('/role/resources', [RoleController::class, 'getResource'])->name('api.getResource');
    Route::get('/role/resources/{role}', [RoleController::class, 'getAllResources'])->name('api.getAllResources');
    Route::post('/role/resources/{role}', [RoleController::class, 'addResource'])->name('api.addResource');
    Route::put('/roles/detach/users/{role}', [RoleController::class, 'removeUserFromRole'])->name('api.removeUserFromRole');
    Route::apiResource('/roles', RoleController::class);

    Route::apiResource('/time-sheet', TimeSheetController::class);
    Route::get('/calendar', [CalendarController::class, 'getMyEvents'])->name('api.calendar.myEvents');
    Route::post('/calendar', [CalendarController::class, 'insertCalendarItem'])->name('api.calendar.insertCalendarItem');
    Route::put('/calendar/{event}', [CalendarController::class, 'update'])->name('api.calendar.update');
    Route::get('/event/{event}', [CalendarController::class, 'view'])->name('api.event.view');
    Route::put('/event/{event}', EventController::class)->name('api.calendar.updateEvent');
    Route::delete('/calendar/{event}', [CalendarController::class, 'destroy'])->name('api.destroy');
    Route::apiResource('/users', UserController::class);
    Route::put('/user/change-password', [UserController::class, 'updatePassword'])->name('api.updatePassword');
    Route::put('/vacation/{event}', VacationRequestController::class)->name('api.vacation.event');

    Route::apiResource('/vacation-groups', VacationGroupController::class);
    Route::get('/vacation-groups/{vacation_group}/users', [VacationGroupUserController::class, 'index'])->name('api.vacationGroupUsers.index');
    Route::post('/vacation-groups/{vacation_group}/users', [VacationGroupUserController::class, 'store'])->name('api.vacationGroupUsers.store');
    Route::delete('/vacation-groups/{vacation_group}/users/{user}', [VacationGroupUserController::class, 'destroy'])->name('api.vacationGroupUsers.destroy');
    Route::get('/vacation/my-stats', [VacationStatsController::class, 'myStats'])->name('api.vacation.myStats');
    Route::get('/vacation/user-stats/{user}', [VacationStatsController::class, 'userStats'])->name('api.vacation.userStats');

    Route::apiResource('/customers', CustomerCompanyController::class);
    Route::apiResource('/invoices-items', InvoiceItemController::class);
    Route::get('/invoices/next-number', [InvoiceController::class, 'nextNumber'])->name('api.invoiceNextNumber');
    Route::get('/invoices/{invoice}/download', [InvoiceController::class, 'download'])->name('api.invoiceDownload');
    Route::post('/invoices/{invoice}/send', [InvoiceController::class, 'send'])->name('api.invoiceSend');
    Route::apiResource('/invoices', InvoiceController::class);
    Route::apiResource('/payments', PaymentController::class);
    Route::apiResource('/currency', CurrencyController::class);
    Route::apiResource('/billing-items', BillingItemController::class);
    Route::apiResource('/invoice/data', InvoiceDataController::class);

    // Hocuspocus auth (user's Bearer token) — must be before the wildcard route
    Route::post('/collaboration/auth', [CollaborationController::class, 'auth'])->name('api.collab.auth');

    Route::post('/collaboration/{document}', function ($document) {
        EditorCollabEvent::dispatch(request()->all(), $document);

        return response()->noContent();
    })->name('api.collab');

    Route::post('/chat/{id}/present', [ChatController::class, 'present'])->name('api.chatPresent');
    Route::post('/chat/{id}/left', [ChatController::class, 'left'])->name('api.chatLeft');

    \App\Helpers\Socket\BroadcastCustom::route();

    Route::post('/logout', function (\Illuminate\Http\Request $request) {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    })->name('api.logout');
});
// Hocuspocus server-to-server (X-Collab-Secret header)
Route::get('/collaboration/documents/{id}', [CollaborationController::class, 'fetchDocument'])->name('api.collab.fetch');
Route::put('/collaboration/documents/{id}', [CollaborationController::class, 'storeDocument'])->name('api.collab.store');

Route::post('/register', RegisterController::class)->name('api.register');
Route::post('/login', LoginController::class)->name('api.login');
Route::middleware('throttle:10,1')->group(function () {
    Route::get('/passkeys/login/options', [PasskeyLoginController::class, 'options'])->name('api.passkeys.login.options');
    Route::post('/passkeys/login', [PasskeyLoginController::class, 'store'])->name('api.passkeys.login');
});
Route::post('/forgot-password', ForgotPasswordController::class)->name('api.forgot-password');
Route::post('/reset-password', ResetPasswordController::class)->name('api.reset-password');
// Video call public routes (guests + authenticated)
Route::middleware('throttle:30,1')->group(function () {
    Route::get('/video-call/{video}/join', [VideoCallController::class, 'getVideoCallToken'])->name('api.get.getVideoCallToken');
    Route::put('/video-call/{video}/join', [VideoCallController::class, 'getVideoCallToken'])->name('api.put.getVideoCallToken');
    Route::post('/video-call/{slug}/request', [VideoCallController::class, 'createJoinRequest'])->name('api.videoCall.createRequest');
});
Route::get('/video-call/{slug}/request/{id}', [VideoCallController::class, 'getRequestStatus'])->middleware('throttle:60,1')->name('api.videoCall.requestStatus');
Route::post('/webhooks/ingest/{token}', WebhookIngestController::class)->middleware('throttle:60,1')->name('api.webhooks.ingest');
Route::post('/webhook', [PusherController::class, 'webhook'])->name('api.webhook');
