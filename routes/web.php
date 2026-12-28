<?php

use App\Enums\OrderStatus;
use App\Http\Controllers\AccountActivityExportController;
use App\Http\Controllers\Admin\GeneratedDocumentDownloadController;
use App\Http\Controllers\Admin\IntakeUploadDownloadController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\CareCloudMsaController;
use App\Http\Controllers\DocumentDownloadController;
use App\Http\Controllers\IntakeAnswersDownloadController;
use App\Http\Controllers\LmsAdminInviteController;
use App\Http\Controllers\OidcController;
use App\Http\Controllers\OrderFormController;
use App\Http\Controllers\PaymentReceiptController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\SignupReminderUnsubscribeController;
use App\Http\Controllers\SsoController;
use App\Models\Account;
use App\Models\ActivityLog;
use App\Models\DiscountCode;
use App\Models\IntakeSubmission;
use App\Models\Lead;
use App\Models\Order;
use App\Models\Package;
use App\Models\PaymentLog;
use App\Models\PlanChangeRequest;
use App\Models\Questionnaire;
use App\Models\User;
use App\Support\SplashScreen;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Public
Route::get('/', function () {
    $packages = Package::where('is_active', true)->orderBy('sort_order')->get()->keyBy('slug');

    // "Welcome back" resume banner: the client's most recent order that's past payment but not
    // yet fully approved — PendingPayment is excluded (that's "you still owe us money", a
    // different message than "continue your intake").
    $resumeOrder = auth()->check()
        ? auth()->user()->orders()
            ->whereIn('status', [OrderStatus::Paid, OrderStatus::IntakeSubmitted, OrderStatus::UnderReview])
            ->latest()
            ->first()
        : null;

    return view('welcome', compact('packages', 'resumeOrder'));
})->name('home');
// The contact form is a popup on the home page now; old links (including ?package=/?addon=) land there and open it.
Route::get('/contact', function (Request $request) {
    $topic = match (true) {
        $request->query('package') === 'complete' => 'quote',
        $request->query('addon') === 'legal-review' => 'legal',
        $request->filled('package') => 'package',
        default => 'general',
    };

    return redirect()->route('home', ['contact' => $topic]);
})->name('contact');

// The welcome video opened (x-splash-screen): it is not shown to this person again.
Route::post('/splash-seen', function (Request $request) {
    if ($user = $request->user()) {
        SplashScreen::markSeen($user);
    }

    return response()->noContent()->withCookie(cookie(SplashScreen::COOKIE, '1', SplashScreen::COOKIE_MINUTES, httpOnly: false));
})->middleware('throttle:30,1')->name('splash.seen');

// Auth
// The package chosen at checkout survives a detour through log in / sign up / forgot password: after
// signing in, the login form sends the client back to the portal with it.
$rememberIntendedPackage = function (Request $request): void {
    if ($request->filled('package')) {
        session(['intended_package' => $request->query('package')]);
    }

    if ($request->filled('billing_cycle')) {
        session(['intended_billing_cycle' => $request->query('billing_cycle')]);
    }

    $providers = filter_var($request->query('billable_providers'), FILTER_VALIDATE_INT);
    if ($providers !== false && $providers >= 0 && $providers <= 9999) {
        session(['intended_billable_providers' => $providers]);
    }
};

Route::get('/login', function (Request $request) use ($rememberIntendedPackage) {
    $rememberIntendedPackage($request);

    return view('auth.login');
})->name('login');
Route::get('/register', function (Request $request) use ($rememberIntendedPackage) {
    $rememberIntendedPackage($request);

    return view('auth.register');
})->name('register');
Route::get('/forgot-password', function (Request $request) use ($rememberIntendedPackage) {
    $rememberIntendedPackage($request);

    return view('auth.forgot-password');
})->name('password.request');
Route::get('/reset-password/{token}', fn (string $token) => view('auth.reset-password', ['token' => $token]))->name('password.reset');
Route::post('/logout', [AuthController::class, 'logout'])->name('logout')->middleware('auth');

// Client portal — guest-accessible: a first-time visitor creates their account as part of
// paying for a package in Step 1, matching the marketplace's combined signup + payment flow.
Route::get('/portal', fn () => view('portal'))->name('portal');

// The checkout's "Read the CareCloud MSA" link: records that the MSA was opened (required before
// the Terms & Conditions can be accepted), then redirects to it. Guest-accessible, like checkout.
Route::get('/carecloud-msa', CareCloudMsaController::class)->name('carecloud.msa');

// "Unsubscribe" link in the "finish signing up" reminder emails (reminders:send-signup). Signed,
// so it works without logging in.
Route::get('/reminders/unsubscribe/{user}', SignupReminderUnsubscribeController::class)
    ->name('reminders.unsubscribe')->middleware('signed');

// SSO — browser-facing half of the token handoff issued by Api\SsoController::issueToken(). Lives
// here (not routes/api.php) because logging in needs the session/cookie middleware the api group
// doesn't have.
Route::get('/sso/consume/{token}', [SsoController::class, 'consume'])->name('sso.consume');

// Empower LMS single sign-on: Marketplace is the OpenID Connect provider for Moodle (config/oidc.php).
Route::get('/.well-known/openid-configuration', [OidcController::class, 'discovery'])->name('oidc.discovery');
Route::get('/oidc/jwks', [OidcController::class, 'jwks'])->name('oidc.jwks');
Route::get('/oauth/authorize', [OidcController::class, 'authorize'])->name('oidc.authorize');
Route::post('/oauth/token', [OidcController::class, 'token'])->name('oidc.token')->middleware('throttle:60,1');
Route::match(['get', 'post'], '/oauth/userinfo', [OidcController::class, 'userinfo'])->name('oidc.userinfo');
Route::get('/oidc/logout', [OidcController::class, 'logout'])->name('oidc.logout');
Route::post('/oidc/logout', [OidcController::class, 'logout'])->name('oidc.logout.confirm');
Route::get('/lms/launch', [OidcController::class, 'launch'])->name('lms.launch')->middleware('auth');
// First "Go to LMS": confirm the practice and pick a role (LMS practice onboarding, v6 A1/B1).
Route::get('/lms/setup', fn () => view('lms.setup'))->name('lms.setup')->middleware('auth');
// LMS practice onboarding Phase 3: the practice admin's team page (v6 C1) and the admin invite link (C4 → C2).
Route::get('/lms/team', fn () => view('lms.team'))->name('lms.team')->middleware('auth');
// Not behind 'auth' (guests go home): the invite has to reach the sign-in page and resume after.
Route::get('/lms/invite/{lmsPractice}', LmsAdminInviteController::class)->name('lms.invite');

// Swagger UI for partner developers integrating the SSO API — reads public/openapi/sso.yaml.
Route::get('/api/docs', fn () => view('docs.sso-api'))->name('api.docs');

Route::middleware('auth')->group(function () {
    Route::get('/documents/{document}/download', [DocumentDownloadController::class, 'show'])
        ->name('documents.download');
    Route::get('/orders/{order}/receipt', [ReceiptController::class, 'show'])
        ->name('orders.receipt');
    Route::get('/orders/{order}/order-form', [OrderFormController::class, 'client'])->name('orders.order-form');
    Route::get('/intake-submissions/{submission}/answers', [IntakeAnswersDownloadController::class, 'show'])
        ->name('intake-submissions.answers');
    Route::get('/account', fn () => view('account.index'))->name('account');
    // Changing the password now lives in My Account's "Sign-in & security" section.
    Route::get('/account/change-password', fn () => redirect()->to(route('account').'#security'))
        ->name('password.edit');
    Route::get('/payments/{paymentLog}/receipt', [PaymentReceiptController::class, 'show'])
        ->name('payments.receipt');
    // The Empower hotline poster: a download that is logged (it is a static file otherwise).
    Route::get('/account/hotline-poster', function (Request $request) {
        // Recorded on the practice's latest order too, so it shows in the admin's account activity and order log.
        ActivityLog::record('document.hotline_poster_downloaded', 'Downloaded the Compliance Hotline Poster', user: $request->user(), order: $request->user()->orders()->latest('id')->first());

        return response()->download(public_path('compliance hotline poster_empower.pdf'), 'compliance-hotline-poster.pdf');
    })->name('account.hotline-poster');
    // My Account › Activity Log › Export CSV / Export PDF (the list as currently filtered).
    Route::get('/account/activity/export/{format}', AccountActivityExportController::class)
        ->whereIn('format', ['csv', 'pdf'])
        ->name('account.activity.export');
});

// Admin panel
Route::middleware(['admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', fn () => view('admin.dashboard'))->name('dashboard');
    Route::get('/submissions', fn () => view('admin.submissions'))->name('submissions');
    Route::get('/submissions/{submission}', fn (IntakeSubmission $submission) => view('admin.submission-detail', compact('submission')))
        ->name('submissions.show');
    Route::get('/documents', fn () => view('admin.documents'))->name('documents');
    Route::get('/generated-documents/{document}/download', [GeneratedDocumentDownloadController::class, 'show'])
        ->name('generated-documents.download');
    Route::get('/specialist-calls', fn () => view('admin.specialist-calls'))->name('specialist-calls');
    Route::get('/leads', fn () => view('admin.leads'))->name('leads');
    Route::get('/leads/create', fn () => view('admin.leads-form'))->name('leads.create');
    Route::get('/leads/{lead}/edit', fn (Lead $lead) => view('admin.leads-form', compact('lead')))
        ->name('leads.edit');
    Route::get('/packages', fn () => view('admin.packages'))->name('packages');
    Route::get('/packages/create', fn () => view('admin.packages-form'))->name('packages.create');
    Route::get('/packages/{package}/edit', fn (Package $package) => view('admin.packages-form', compact('package')))
        ->name('packages.edit');
    Route::get('/discount-codes', fn () => view('admin.discount-codes'))->name('discount-codes');
    Route::get('/discount-codes/create', fn () => view('admin.discount-codes-form'))->name('discount-codes.create');
    Route::get('/discount-codes/{discountCode}/edit', fn (DiscountCode $discountCode) => view('admin.discount-codes-form', compact('discountCode')))
        ->name('discount-codes.edit');
    Route::get('/discount-codes/{discountCode}/send', fn (DiscountCode $discountCode) => view('admin.discount-codes-send', compact('discountCode')))
        ->name('discount-codes.send');
    Route::get('/intake-uploads/{upload}/download', [IntakeUploadDownloadController::class, 'show'])
        ->name('uploads.download');
    Route::get('/intake-questions', fn () => view('admin.intake-questions'))->name('intake-questions');
    Route::get('/questionnaires', fn () => view('admin.questionnaires'))->name('questionnaires');
    Route::get('/questionnaires/create', fn () => view('admin.questionnaires-form'))->name('questionnaires.create');
    Route::get('/questionnaires/{questionnaire}/edit', fn (Questionnaire $questionnaire) => view('admin.questionnaires-form', compact('questionnaire')))
        ->name('questionnaires.edit');
    // Accounts & Users section (sidebar group): dashboard, accounts, intake reminders, users.
    Route::get('/accounts/dashboard', fn () => view('admin.accounts-dashboard'))->name('accounts.dashboard');
    Route::get('/accounts', fn () => view('admin.accounts'))->name('accounts');
    Route::get('/accounts/{account}', fn (Account $account) => view('admin.account', compact('account')))->whereNumber('account')->name('accounts.show');
    Route::get('/intake-reminders', fn () => view('admin.intake-reminders'))->name('intake-reminders');
    Route::get('/users', fn () => view('admin.users'))->name('users');
    Route::get('/users/create', fn () => view('admin.users-form'))->name('users.create');
    Route::get('/users/{user}/edit', fn (User $user) => view('admin.user-edit', compact('user')))
        ->name('users.edit');
    Route::get('/plan-changes', fn () => view('admin.plan-changes'))->name('plan-changes');
    Route::get('/plan-changes/{planChange}', fn (PlanChangeRequest $planChange) => view('admin.plan-change', compact('planChange')))->whereNumber('planChange')->name('plan-changes.show');
    Route::get('/settings/approvers', fn () => view('admin.approvers'))->name('settings.approvers');
    Route::get('/orders', fn () => view('admin.orders'))->name('orders');
    Route::get('/orders/{order}/edit', fn (Order $order) => view('admin.orders-form', compact('order')))
        ->name('orders.edit');
    Route::get('/orders/{order}/order-form', [OrderFormController::class, 'admin'])->name('orders.order-form');
    Route::get('/lms-requests', fn () => view('admin.lms-requests'))->name('lms-requests');
    Route::get('/activity-log', fn () => view('admin.activity-log'))->name('activity-log');
    Route::get('/payment-logs', fn () => view('admin.payment-logs'))->name('payment-logs');
    Route::get('/payment-logs/{paymentLog}', fn (PaymentLog $paymentLog) => view('admin.payment-log-detail', compact('paymentLog')))
        ->name('payment-logs.show');
});

// Any URL that doesn't match a route above (typo, stale link, etc.) — send the visitor home
// instead of showing the default 404 page.
Route::fallback(fn () => redirect()->route('home'));
