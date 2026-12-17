<?php

use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Admin\SecurityObjectController;
use App\Http\Controllers\Admin\SecurityPermissionController;
use App\Http\Controllers\Admin\SecurityRoleController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\WelcomeController;
use App\Http\Controllers\FileController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\Admin\AdminUserController;
use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\QuoteController;
use App\Http\Controllers\FolderController;
use App\Http\Controllers\HospitalController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\Admin\CountryController;
use App\Http\Controllers\Admin\SickController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\SimulatorController;
use App\Models\User;
use Illuminate\Foundation\Auth\EmailVerificationRequest;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

// health check (used by uptime monitors / load balancers)
Route::get('/up', function () {
    try {
        \Illuminate\Support\Facades\DB::connection()->getPdo();
        $db = 'ok';
    } catch (\Throwable $e) {
        $db = 'down';
    }

    return response()->json([
        'status' => $db === 'ok' ? 'ok' : 'degraded',
        'database' => $db,
        'time' => now()->toIso8601String(),
    ], $db === 'ok' ? 200 : 503);
})->name('health');

// visitor or prospect

//home
Route::get('/', [WelcomeController::class, 'index'])->name('home');
Route::get('/sitemap.xml', [\App\Http\Controllers\SitemapController::class, 'index'])->name('sitemap');
Route::get('/faq', [WelcomeController::class, 'faq'])->name('faq');
Route::get('/pc', [WelcomeController::class, 'pc'])->name('pc');
Route::get('/cgu', [WelcomeController::class, 'cgu'])->name('cgu');

//form contact classic
Route::get('/contact', [WelcomeController::class, 'contactForm'])->name('contact.form');
Route::post('/contact', [WelcomeController::class, 'contact'])->name('contact');
Route::post('/search', [WelcomeController::class, 'search'])->name('search');

//
Route::get('/quote', [QuoteController::class, 'add'])->name('quote');
Route::post('/quote', [QuoteController::class, 'create']);

// Signed "magic access" link from the devis e-mail: opens the client's devis
// without a password (the account is created without one on a guest request).
Route::get('/acces-devis/{quote}', [QuoteController::class, 'access'])
    ->name('quote.access')->middleware(['signed', 'throttle:10,1']);

//hospital
Route::get('/list-hospitals', [HospitalController::class, 'index'])->name('list-hospitals');

// Page the PSP sends the client back to: read-only, the confirmed webhook is
// the only writer (audit C3).
// Each visit of a pending payment asks PVit for its status: bounded per client.
Route::get('/paiement/retour', \App\Http\Controllers\PaymentReturnController::class)->middleware(['auth', 'throttle:20,1'])->name('payment.return');

// PVit status notification (unsigned by PVit: token in the URL, then a
// server-to-server status inquiry). Throttled: public endpoint.
Route::post('/notify/pvit/{token}', \App\Http\Controllers\PvitWebhookController::class)->middleware(['throttle:60,1', \App\Http\Middleware\LogPvitNotification::class])->name('notify-pvit');



//simulator
Route::get('/simulator', [SimulatorController::class, 'index'])->name('simulator');
Route::post('/simulate', [SimulatorController::class, 'search'])->middleware('throttle:30,1')->name('simulate');
Route::get('/simulation/{reference}', [SimulatorController::class, 'show'])->name('simulation.show');

//public case tracking (patient) — tracking number + phone
// Throttled: the (tracking number, phone) pair is otherwise brute-forceable,
// which would expose another patient's case status.
Route::get('/track-case', [\App\Http\Controllers\TrackController::class, 'form'])->name('track.form');
Route::post('/track-case', [\App\Http\Controllers\TrackController::class, 'track'])->middleware('throttle:10,1')->name('track.track');

//public AI assistant (guarded Q&A)
Route::get('/assistant', [\App\Http\Controllers\AiAssistantController::class, 'form'])->name('assistant.form');
Route::post('/assistant', [\App\Http\Controllers\AiAssistantController::class, 'ask'])->name('assistant.ask')->middleware('throttle:10,1');
Route::post('/assistant/chat', [\App\Http\Controllers\AiAssistantController::class, 'chat'])->name('assistant.chat')->middleware('throttle:10,1');



// Throttled as a group: Auth::routes() ships registration and password-reset
// endpoints with no rate limiting, allowing account enumeration and mail flood
// (aggravated by the synchronous mailer).
Route::middleware('throttle:20,1')->group(function () {
    Auth::routes();
});

// Medical workflow — Doctor space
Route::middleware(['auth', 'workflow_role:doctor'])->prefix('doctor')->group(function () {
    Route::get('/cases', [\App\Http\Controllers\Doctor\CaseController::class, 'index'])->name('doctor.cases');
    // create/store BEFORE /cases/{case} so "create" is not bound as a {case}.
    Route::get('/cases/create', [\App\Http\Controllers\Doctor\CaseController::class, 'create'])->name('doctor.cases.create');
    Route::post('/cases', [\App\Http\Controllers\Doctor\CaseController::class, 'store'])->name('doctor.cases.store');
    Route::get('/cases/{case}', [\App\Http\Controllers\Doctor\CaseController::class, 'show'])->name('doctor.cases.show');
    Route::get('/cases/{case}/edit', [\App\Http\Controllers\Doctor\CaseController::class, 'edit'])->name('doctor.cases.edit');
    Route::put('/cases/{case}', [\App\Http\Controllers\Doctor\CaseController::class, 'update'])->name('doctor.cases.update');
    Route::delete('/cases/{case}', [\App\Http\Controllers\Doctor\CaseController::class, 'destroy'])->name('doctor.cases.destroy');
    Route::post('/cases/{case}/send-to-cnamgs', [\App\Http\Controllers\Doctor\CaseController::class, 'sendToCnamgs'])->name('doctor.cases.send');
    Route::post('/cases/{case}/reject', [\App\Http\Controllers\Doctor\CaseController::class, 'reject'])->name('doctor.cases.reject');
    Route::post('/cases/{case}/request-information', [\App\Http\Controllers\Doctor\CaseController::class, 'requestInformation'])->name('doctor.cases.request-info');
});

// Medical workflow — CNAMGS space
Route::middleware(['auth', 'workflow_role:cnamgs'])->prefix('cnamgs')->group(function () {
    Route::get('/cases', [\App\Http\Controllers\Cnamgs\CaseController::class, 'index'])->name('cnamgs.cases');
    Route::get('/cases/{case}', [\App\Http\Controllers\Cnamgs\CaseController::class, 'show'])->name('cnamgs.cases.show');
    Route::post('/cases/{case}/update-status', [\App\Http\Controllers\Cnamgs\CaseController::class, 'updateStatus'])->name('cnamgs.cases.status');
});

// Medical staff shared profile (doctor + cnamgs)
Route::middleware('auth')->group(function () {
    Route::get('/espace-medical/profil', [\App\Http\Controllers\MedicalController::class, 'profile'])->name('medical.profile');
    Route::post('/espace-medical/profil', [\App\Http\Controllers\MedicalController::class, 'updateProfile'])->name('medical.profile.update');
});

Route::get('logout', [LoginController::class, 'logout']);
// This custom POST /login is declared after Auth::routes() and therefore
// overrides it — which also dropped Fortify's 'login' rate limiter. Without a
// throttle here, credential stuffing on the platform is unbounded.
Route::post('login', [LoginController::class, 'authenticate'])->middleware('throttle:10,1');
Route::get('503', function () {
    return 'Accès non autorisé';
});
Route::get('404', function () {
    return 'Page non trouvée';
});

Route::get('/email/verify/{id}/{hash}', function (EmailVerificationRequest $request) {
    $request->fulfill();
    return redirect('/profil');
})->middleware(['auth', 'signed'])->name('verification.verify');

Route::get('/email/verify', function () {
    return redirect('/profil')->with('error', "Vous devez verifier votre email pour accéder à cette page.");
})->middleware('auth')->name('verification.notice');

Route::get('/email/verification-notification', function () {
    $user = User::find(auth()->user()->id);
    $user->sendEmailVerificationNotification();

    return back()->with('success', 'Le lien de vérification a été envoyé. Consultez votre boîte mail (les spams également) pour valider votre email.');
})->middleware(['auth', 'throttle:6,1'])->name('verification.send');

// users connect

Route::middleware('auth')->group(function () {

    //cards
    Route::get('/list-services', [ServiceController::class, 'index'])->name('list-services');

    //requests_card
    Route::get('/folder', [FolderController::class, 'add'])->name('folder');
    Route::post('/folder', [FolderController::class, 'create']);
    Route::get('/list-folder', [FolderController::class, 'index'])->name('list-folder');
    Route::post('/folder/quote/{quote}', [FolderController::class, 'quote']);
    // Starting a charge calls the PSP: POST + CSRF and throttled; admins only
    // while PVit runs on its lab account (PVIT_LAB).
    Route::post('/folder/pay/{folder}', [FolderController::class, 'pay'])->middleware(['throttle:5,1', 'payment.open']);

    Route::post('/quote/pay/{quote}', [QuoteController::class, 'pay'])->middleware(['throttle:5,1', 'payment.open']);
    Route::get('/quote/payment/{quote}', [QuoteController::class, 'payment']);

    //secure document downloads (auth + policy + field whitelist)
    Route::get('/files/quotes/{quote}/{field}', [FileController::class, 'downloadQuote'])->name('files.quote');
    Route::get('/files/folders/{folder}/{field}', [FileController::class, 'downloadFolder'])->name('files.folder');

    //query
    Route::get('/list-quotes', [QuoteController::class, 'index'])->name('list-quotes');
    Route::post('/folder', [FolderController::class, 'create']);

    //payment
    Route::get('/list-payments', [PaymentController::class, 'payments'])->name('payments');

    //user
    Route::get('/profil', [UserController::class, 'profil'])->name('profil');
    Route::get('/user/{user}', [UserController::class, 'edit']);
    Route::post('/user/{user}', [UserController::class, 'update']);
    Route::get('/userpassword/{user}', [UserController::class, 'editPassword']);
    Route::post('/userpassword/{user}', [UserController::class, 'updatePassword']);
});


/*
| Backend
*/
Route::prefix('admin')->namespace('Admin')->middleware('admin')->group(function () {

    Route::get('security-role', [SecurityRoleController::class, 'index']);
    Route::post('security-role/delete/{_id}', [SecurityRoleController::class, 'delete']);
    Route::post('security-role', [SecurityRoleController::class, 'save']);
    Route::get('security-role/edit/{_id}', [SecurityRoleController::class, 'edit']);

    Route::get('security-object', [SecurityObjectController::class, 'index']);
    Route::post('security-object/delete/{_id}', [SecurityObjectController::class, 'delete']);
    Route::post('security-object', [SecurityObjectController::class, 'save']);
    Route::get('security-object/edit/{_id}', [SecurityObjectController::class, 'edit']);

    Route::get('security-permission', [SecurityPermissionController::class, 'index']);
    Route::post('security-permission/delete/{_id}', [SecurityPermissionController::class, 'delete']);
    Route::post('security-permission', [SecurityPermissionController::class, 'save']);
    Route::post('security-permission/edit/{_id}', [SecurityRoleController::class, 'permission']);


    Route::get('/dashboard', [AdminController::class, 'index'])->name('admin-dashboard');

    //medical cases (assignment + deadlines)
    Route::get('/medical-cases', [\App\Http\Controllers\Admin\MedicalCaseController::class, 'index'])->name('admin.medical-cases');
    Route::post('/medical-cases/{case}/assign', [\App\Http\Controllers\Admin\MedicalCaseController::class, 'assign'])->name('admin.medical-cases.assign');

    //site images (settings)
    Route::get('/site-images', [\App\Http\Controllers\Admin\SiteSettingController::class, 'index'])->name('admin-site-images');
    Route::post('/site-images', [\App\Http\Controllers\Admin\SiteSettingController::class, 'update']);

    //assistant IA — base de connaissances (FAQ)
    Route::get('/assistant-knowledge', [\App\Http\Controllers\Admin\KnowledgeController::class, 'index'])->name('admin-assistant-knowledge');
    Route::post('/assistant-knowledge', [\App\Http\Controllers\Admin\KnowledgeController::class, 'store']);
    Route::post('/assistant-knowledge/{entry}', [\App\Http\Controllers\Admin\KnowledgeController::class, 'update']);

    //personnel médical (médecins + CNAMGS)
    Route::get('/staff', [\App\Http\Controllers\Admin\StaffController::class, 'index'])->name('admin-staff');
    Route::post('/staff', [\App\Http\Controllers\Admin\StaffController::class, 'store']);
    Route::post('/staff/{user}', [\App\Http\Controllers\Admin\StaffController::class, 'update']);

    //Services
    Route::get('/list-services', [AdminController::class, 'listServices'])->name('admin-list-services');
    Route::post('/service', [ServiceController::class, 'create']);
    Route::post('/service/{service}', [ServiceController::class, 'update']);

    //simulators
    Route::get('/list-simulators', [AdminController::class, 'listSimulators'])->name('admin-list-simulators');
    Route::post('/simulator', [SimulatorController::class, 'create']);
    Route::post('/simulator/{simulator}', [SimulatorController::class, 'update']);

    Route::get('/list-simulators-items', [SimulatorController::class, 'items'])->name('admin-list-items');
    Route::post('/simulator-item', [SimulatorController::class, 'create_item']);
    Route::post('/simulator-item/{simulator}', [SimulatorController::class, 'update_item']);

    //sicks
    Route::get('/list-sicks', [AdminController::class, 'listSicks'])->name('admin-list-sicks');
    Route::post('/sick', [SickController::class, 'create']);
    Route::post('/sick/{sick}', [SickController::class, 'update']);

    //hospital
    Route::post('/hospital', [HospitalController::class, 'create']);
    Route::get('/list-hospitals', [AdminController::class, 'listHospitals'])->name('admin-list-hospitals');
    Route::post('/hospital/{hospital}', [HospitalController::class, 'update']);
    Route::post('/hospital-sick/{hospital}', [HospitalController::class, 'sick']);

    //folder
    Route::get('/list-folders', [AdminController::class, 'listFolders'])->name('admin-list-folders');
    Route::post('/folder/{folder}', [FolderController::class, 'update']);
    Route::post('/folder-state/{folder}', [FolderController::class, 'updateState']);

    //payment
    Route::get('/list-payments', [AdminController::class, 'listPayments'])->name('admin-list-payments');

    //quote
    Route::get('/list-quotes', [AdminController::class, 'listQuotes'])->name('admin-list-quotes');
    Route::post('/quotes/{quotes}', [QuoteController::class, 'update']);
    Route::post('/quotes-state/{quotes}', [QuoteController::class, 'updateState']);

    //country
    Route::get('/list-countries', [AdminController::class, 'listCountries'])->name('admin-list-countries');
    Route::get('/list-towns', [AdminController::class, 'listTowns'])->name('admin-list-towns');
    Route::post('/country', [CountryController::class, 'create']);
    Route::post('/country/{country}', [CountryController::class, 'update']);
    Route::post('/town', [CountryController::class, 'createTown']);
    Route::post('/town/{town}', [CountryController::class, 'updateTown']);

    //user
    Route::get('/list-users', [AdminUserController::class, 'list'])->name('admin-list-users');
    Route::get('/admin-profil', [AdminUserController::class, 'profil'])->name('admin-profil');
    Route::get('/register', [AdminUserController::class, 'register'])->name('admin-register');
    Route::post('/register', [AdminUserController::class, 'create']);
    Route::post('/admin-user/{user}', [AdminUserController::class, 'update']);
});
