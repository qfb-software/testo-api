<?php

use App\Http\Controllers\Api\TestoController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\PersonalAccessToken;

Route::post('/login', [TestoController::class, 'login'])->middleware('throttle:10,1');
Route::post('/mobile/login', [TestoController::class, 'mobileLogin'])->middleware('throttle:10,1');
Route::middleware('auth:sanctum')->group(function (): void {
    Route::post('/logout', function (Request $request) {
        $accessToken = $request->user()->currentAccessToken();
        if ($accessToken instanceof PersonalAccessToken) {
            $accessToken->delete();
        } else {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['ok' => true]);
    });
    Route::get('/me', fn (Request $request) => $request->user()->only('id', 'name', 'email', 'role'));
    Route::get('/branches', [TestoController::class, 'branches']);
    Route::get('/documents', [TestoController::class, 'documents']);
    Route::get('/documents/{document}/download', [TestoController::class, 'downloadDocument']);
    Route::get('/tablet/branches/{branch}/forms', [TestoController::class, 'tabletForms']);
    Route::post('/tablet/branches/{branch}/forms/{form}/submit', [TestoController::class, 'submit']);
    Route::get('/reports', [TestoController::class, 'reports']);
    Route::get('/reports/pdf', [TestoController::class, 'reportPdf']);
    Route::middleware('branch-manager')->prefix('admin')->group(function (): void {
        Route::get('/branches', [TestoController::class, 'adminBranches']);
        Route::get('/forms', [TestoController::class, 'nodes']);
        Route::get('/products', [TestoController::class, 'products']);
        Route::get('/measurement-methods', [TestoController::class, 'measurementMethods']);
        Route::get('/branches/{branch}/forms', [TestoController::class, 'branchAssignments']);
        Route::put('/branches/{branch}/folder-translations', [TestoController::class, 'updateBranchFolderTranslation']);
        Route::post('/branches/{branch}/folders/{folder}/translate', [TestoController::class, 'translateBranchFolder']);
        Route::put('/branches/{branch}/forms', [TestoController::class, 'assignForms']);
        Route::post('/branches/{branch}/forms', [TestoController::class, 'createBranchForm']);
        Route::post('/branches/{branch}/copy-forms', [TestoController::class, 'copyBranchForms']);
        Route::post('/branches/{branch}/forms/{form}/copy', [TestoController::class, 'copyBranchForm']);
        Route::put('/branches/{branch}/forms/{form}/shifts', [TestoController::class, 'updateAssignedShifts']);
        Route::put('/branches/{branch}/forms/{form}/category', [TestoController::class, 'updateAssignedCategory']);
        Route::put('/branches/{branch}/forms/{form}', [TestoController::class, 'updateBranchForm']);
        Route::post('/branches/{branch}/forms/{form}/translate', [TestoController::class, 'translateBranchForm']);
        Route::put('/branches/{branch}/categories/{category}', [TestoController::class, 'updateBranchCategory']);
        Route::delete('/branches/{branch}/categories/{category}', [TestoController::class, 'deleteBranchCategory']);
    });
    Route::middleware('admin')->prefix('admin')->group(function (): void {
        Route::post('/branches', [TestoController::class, 'createBranch']);
        Route::put('/branches/{branch}', [TestoController::class, 'updateBranch']);
        Route::delete('/branches/{branch}', [TestoController::class, 'deleteBranch']);
        Route::post('/products', [TestoController::class, 'createProduct']);
        Route::put('/products/{product}', [TestoController::class, 'updateProduct']);
        Route::delete('/products/{product}', [TestoController::class, 'deleteProduct']);
        Route::post('/measurement-methods', [TestoController::class, 'createMeasurementMethod']);
        Route::put('/measurement-methods/{measurementMethod}', [TestoController::class, 'updateMeasurementMethod']);
        Route::post('/forms', [TestoController::class, 'createNode']);
        Route::post('/forms/{node}/copy-folder', [TestoController::class, 'copyFolder']);
        Route::post('/forms/{node}/draft-version', [TestoController::class, 'createDraftVersion']);
        Route::put('/forms/reorder', [TestoController::class, 'reorderNodes']);
        Route::put('/forms/{node}', [TestoController::class, 'updateNode']);
        Route::put('/forms/{node}/mode', [TestoController::class, 'updateFormMode']);
        Route::delete('/forms/{node}', [TestoController::class, 'deleteNode']);
        Route::post('/documents', [TestoController::class, 'uploadDocument']);
        Route::post('/users', [TestoController::class, 'createUser']);
        Route::get('/users', [TestoController::class, 'users']);
        Route::put('/users/{user}', [TestoController::class, 'updateUser']);
        Route::delete('/users/{user}', [TestoController::class, 'deleteUser']);
    });
});
