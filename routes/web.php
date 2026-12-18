<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\DpdpController;
use App\Http\Controllers\FieldVerificationController;
use App\Http\Controllers\OnboardController;
use App\Http\Controllers\TotController;
use App\Http\Controllers\SignedTotController;
use App\Http\Controllers\TotDocumentController;
use App\Http\Controllers\TotListController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'landing');

// Emailed invitation link. The token is the only identifier in a URL; it is moved into the server-side session at once.
Route::get('/onboard/{token}', [OnboardController::class, 'show'])
    ->where('token', '.{10,2000}')->middleware('throttle:30,1')->name('onboard');
Route::get('/link-invalid', [OnboardController::class, 'invalid'])->name('link.invalid');

// Landing page after a signer signs in eMudhra (the Admin's EMSIGNER_REDIRECT_URL). Public: the signer arrives straight from eMudhra, so no login,
// no session and no cookies. Whatever query values eMudhra appends are never read, shown or logged; no API call is made.
Route::view('/esign/success', 'esign-success')->withoutMiddleware([
    \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
    \Illuminate\Cookie\Middleware\EncryptCookies::class,
    \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
])->name('esign.success');

// Vendor sign-in: e-mail, then the one-time code sent to it (no password). /sign-in is for a vendor who opened the invitation link,
// /login for a returning vendor; both work the same way and only differ by the link token the first one carries.
Route::get('/login', [AuthController::class, 'loginForm'])->name('login');
Route::get('/sign-in', [AuthController::class, 'create'])->name('sign-in');
foreach (['login', 'sign-in'] as $page) {
    Route::post("/$page/code", [AuthController::class, 'requestCode'])->middleware(['throttle:sign-in', 'client.decrypt:email'])->name("$page.code");
    Route::post("/$page/resend", [AuthController::class, 'resendCode'])->middleware('throttle:sign-in')->name("$page.resend");
    Route::post("/$page/change-email", [AuthController::class, 'changeEmail'])->name("$page.change");
    Route::post("/$page", [AuthController::class, 'verifyCode'])->middleware(['throttle:sign-in', 'client.decrypt:otp'])->name("$page.verify");
}

// DPDP: the notice and the withdrawal page are public (linked from every footer); the choices are POSTs for a signed-in vendor.
Route::get('/dpdp-notice', [DpdpController::class, 'notice'])->name('dpdp.notice');
Route::get('/dpdp/withdraw', [DpdpController::class, 'withdrawForm'])->name('dpdp.withdraw');
Route::get('/dpdp/withdrawn', [DpdpController::class, 'withdrawn'])->name('dpdp.withdrawn');

Route::middleware('vendor')->group(function () {
    Route::post('/dpdp-notice', [DpdpController::class, 'decide'])->middleware('throttle:20,1')->name('dpdp.consent');
    Route::post('/dpdp/withdraw', [DpdpController::class, 'withdraw'])->middleware('throttle:5,1')->name('dpdp.withdraw.store');
    Route::get('/tots', [TotListController::class, 'index'])->name('tots.index');
    Route::post('/tots/select', [TotListController::class, 'select'])->name('tots.select');
    // Background Cashfree checks while the vendor fills the form (POST + CSRF; each call can cost money, hence the throttles)
    Route::post('/verify/pan', [FieldVerificationController::class, 'pan'])->middleware('throttle:30,1')->name('verify.pan');
    Route::post('/verify/gstin', [FieldVerificationController::class, 'gstin'])->middleware('throttle:30,1')->name('verify.gstin');
    Route::post('/verify/ifsc', [FieldVerificationController::class, 'ifsc'])->middleware('throttle:30,1')->name('verify.ifsc');
    Route::post('/verify/bank', [FieldVerificationController::class, 'bank'])->middleware('throttle:10,1')->name('verify.bank');
    Route::get('/home', [TotController::class, 'show'])->name('home');
    Route::get('/tot/signed', [SignedTotController::class, 'show'])->name('tot.signed');
    Route::get('/tot/signed/file', [SignedTotController::class, 'file'])->middleware('throttle:30,1')->name('tot.signed.file');
    Route::post('/tot/draft', [TotController::class, 'save'])->name('tot.draft');
    Route::post('/tot/submit', [TotController::class, 'submit'])->middleware('throttle:10,1')->name('tot.submit');
    Route::post('/tot/autosave', [TotController::class, 'autosave'])->middleware('throttle:60,1')->name('tot.autosave');
    Route::post('/tot/documents', [TotDocumentController::class, 'store'])->middleware('throttle:20,1')->name('tot.documents.store');
    Route::post('/tot/documents/remove', [TotDocumentController::class, 'destroy'])->name('tot.documents.destroy');
    Route::post('/logout', [AuthController::class, 'destroy'])->name('logout');
});
