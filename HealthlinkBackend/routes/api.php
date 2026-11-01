<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\EligibleMembersController;
use App\Http\Controllers\Api\FamilyController;
use App\Http\Controllers\Api\ForkController;
use App\Http\Controllers\Api\HouseholdController;
use App\Http\Controllers\Api\MemberController;
use App\Http\Controllers\Api\OrgController;
use App\Http\Controllers\Api\ServiceRecordController;
use App\Http\Controllers\Api\SubmissionController;
use App\Http\Controllers\Api\MasterlistController;
use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\WraController;
use App\Http\Controllers\Api\RecordsController;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login']);

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/dashboard', DashboardController::class);

    Route::get('/clusters', [OrgController::class, 'clusters']);
    Route::get('/barangays', [OrgController::class, 'barangays']);
    Route::get('/reference-data', [OrgController::class, 'reference']);

    Route::middleware('role:admin')->group(function () {
        Route::post('/clusters', [OrgController::class, 'storeCluster']);
        Route::put('/clusters/{cluster}', [OrgController::class, 'updateCluster']);
        Route::put('/clusters/{cluster}/barangays', [OrgController::class, 'setClusterBarangays']);
        Route::post('/barangays', [OrgController::class, 'storeBarangay']);
        Route::put('/barangays/{barangay}', [OrgController::class, 'updateBarangay']);
        Route::delete('/barangays/{barangay}', [OrgController::class, 'destroyBarangay']);
        Route::post('/assign-user-cluster', [OrgController::class, 'assignUserCluster']);
        Route::post('/assign-cluster-head', [OrgController::class, 'assignClusterHead']);
    });

    Route::middleware('role:admin,bhw-head,rhm-head')->group(function () {
        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users', [UserController::class, 'store']);
        Route::get('/users/{user}', [UserController::class, 'show']);
        Route::put('/users/{user}', [UserController::class, 'update']);
        Route::put('/users/{user}/password', [UserController::class, 'password']);
    });

    // Family / household / member (§6-7) — implemented in next step, routes pre-registered
    Route::apiResource('families', FamilyController::class);
    // Carry a locked record forward into the next calendar year's working copy
    // (annual household collection). Used by offline sync after a lock-409.
    Route::post('fork', [ForkController::class, 'store']);
    Route::apiResource('households', HouseholdController::class);
    Route::apiResource('members', MemberController::class);

    // Service records (§8)
    Route::apiResource('deworming', ServiceRecordController::class)->parameters(['deworming' => 'record']);
    Route::get('/service-options', [ServiceRecordController::class, 'options']);

    // Submissions workflow (§9-10)
        Route::apiResource('submissions', SubmissionController::class)->only(['index', 'store', 'show', 'destroy']);
        Route::post('/submissions/{submission}/transition', [SubmissionController::class, 'transition']);

    // Derived data (§8 masterlist, §16 analytics, §17 reports)
    Route::get('/records', [RecordsController::class, 'index']);
    Route::get('/records/{type}/{id}', [RecordsController::class, 'show']);
    Route::get('/masterlist', [MasterlistController::class, 'index']);
    Route::get('/wra', [WraController::class, 'index']);
    // D/V eligible members, generated from PHN-received households.
    Route::get('/eligible-members', [EligibleMembersController::class, 'index']);
    Route::get('/analytics/summary', [AnalyticsController::class, 'summary']);
    Route::get('/reports/excel', [ReportController::class, 'legacyExcel']);
    Route::get('/reports/pdf', [ReportController::class, 'legacyPdf']);
    Route::post('/reports/queue', [ReportController::class, 'queue']);
    Route::get('/reports/files/{filename}', [ReportController::class, 'download']);
    // Survey reports (§17). {report} is one of ReportScope::REPORTS.
    Route::get('/reports/surveys', [ReportController::class, 'catalogue']);
    Route::get('/reports/surveys/{report}', [ReportController::class, 'preview']);
    Route::get('/reports/surveys/{report}/excel', [ReportController::class, 'excel']);
    Route::get('/reports/surveys/{report}/pdf', [ReportController::class, 'pdf']);

    // Notifications (header bell)
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll']);
    Route::delete('/notifications/clear-read', [NotificationController::class, 'clearRead']);
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'read']);
    Route::delete('/notifications/{notification}', [NotificationController::class, 'destroy']);
});
