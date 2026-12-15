<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Installer\InstallerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class InstallerController extends Controller
{
    public function __construct(
        protected InstallerService $installerService
    ) {}

    /**
     * Display the installation wizard.
     */
    public function show(Request $request): View|RedirectResponse
    {
        if ($this->isAlreadyProvisioned()) {
            return redirect()->route('login')->with('info', 'Application is already installed and installer is locked.');
        }

        $requirements = $this->installerService->checkRequirements();
        $defaultAppUrl = $request->getSchemeAndHttpHost() ?: config('app.url', 'http://localhost:8000');

        return view('installer.index', [
            'requirements' => $requirements,
            'mysqlHost' => config('database.connections.mysql.host'),
            'mysqlPort' => (int) config('database.connections.mysql.port'),
            'defaultDriver' => config('database.default', 'sqlite'),
            'defaultAppUrl' => $defaultAppUrl,
        ]);
    }

    /**
     * Return requirements check as JSON for dynamic verification.
     */
    public function requirements(): JsonResponse
    {
        if ($this->isAlreadyProvisioned()) {
            return response()->json(['error' => 'Application is already installed and installer is locked.'], 403);
        }

        return response()->json($this->installerService->checkRequirements());
    }

    /**
     * Test database connectivity dynamically from installer wizard.
     */
    public function testDatabase(Request $request): JsonResponse
    {
        if ($this->isAlreadyProvisioned()) {
            return response()->json(['error' => 'Application is already installed and installer is locked.'], 403);
        }

        $validated = $request->validate([
            'driver' => 'required|string|in:sqlite,mysql',
            'database_path' => 'nullable|string',
            'host' => 'nullable|string',
            'port' => 'bail|nullable|integer|between:1,65535',
            'database' => 'nullable|string',
            'username' => 'nullable|string',
            'password' => 'nullable|string',
        ]);

        $result = $this->installerService->testDatabase($validated);

        if (! $result['success']) {
            return response()->json($result, 422);
        }

        return response()->json($result);
    }

    /**
     * Process installation, configure database, migrate, seed reference data, and create the single user account.
     */
    public function install(Request $request): JsonResponse|RedirectResponse
    {
        $installLock = $this->installerService->acquireInstallLock();

        if ($installLock === null) {
            if ($request->wantsJson()) {
                return response()->json(['error' => 'Another installation is already in progress.'], 409);
            }

            return back()->withErrors(['error' => 'Another installation is already in progress.']);
        }

        try {
            return $this->performInstall($request);
        } finally {
            $this->installerService->releaseInstallLock($installLock);
        }
    }

    /**
     * Perform installation while holding the exclusive installer lock.
     */
    protected function performInstall(Request $request): JsonResponse|RedirectResponse
    {
        if ($this->isAlreadyProvisioned()) {
            if ($request->wantsJson()) {
                return response()->json(['error' => 'Application is already installed.'], 400);
            }

            return redirect()->route('login')->with('warning', 'Application is already installed.');
        }

        $rawAppUrl = $request->input('app_url');
        if ($rawAppUrl && ! preg_match('~^https?://~i', (string) $rawAppUrl)) {
            $request->merge(['app_url' => 'https://'.$rawAppUrl]);
        }

        $validated = $request->validate([
            // Application URL / Domain
            'app_url' => 'nullable|url|max:255',

            // Database parameters (defaults to current driver if omitted for testing compatibility)
            'database_driver' => 'nullable|string|in:sqlite,mysql',
            'driver' => 'nullable|string|in:sqlite,mysql',
            'db_path' => ['nullable', 'string', 'max:255', $this->noControlCharsRule()],
            'database_path' => ['nullable', 'string', 'max:255', $this->noControlCharsRule()],
            'db_host' => ['nullable', 'string', 'max:255', $this->noControlCharsRule()],
            'host' => ['nullable', 'string', 'max:255', $this->noControlCharsRule()],
            'db_port' => 'bail|nullable|integer|between:1,65535',
            'port' => 'bail|nullable|integer|between:1,65535',
            'db_database' => 'nullable|string|max:100',
            'database' => 'nullable|string|max:100',
            'db_username' => ['nullable', 'string', 'max:100', $this->noControlCharsRule()],
            'db_password' => ['nullable', 'string', 'max:255', $this->noControlCharsRule()],

            // User account credentials (ONLY this user is created)
            'name' => 'required|string|max:255',
            'username' => 'required|string|min:3|max:50|alpha_dash|not_regex:/^(guest|system)$/i',
            'email' => 'required|email|max:255',
            'password' => 'required|string|min:6|confirmed',
            'office_id' => 'nullable|string|max:10',
            'agent_id' => 'nullable|string|max:10',
        ]);

        $requirements = $this->installerService->checkRequirements();
        if (! $requirements['satisfied']) {
            $errorMessage = 'Server environment does not satisfy all installation requirements.';
            if ($request->wantsJson()) {
                return response()->json(['error' => $errorMessage, 'requirements' => $requirements], 422);
            }

            return back()->withErrors(['requirements' => $errorMessage]);
        }

        // 1. Determine & test database configuration
        $dbDriver = $validated['database_driver'] ?? $validated['driver'] ?? config('database.default', 'sqlite');
        $dbConfig = [
            'driver' => $dbDriver,
            'database_path' => $validated['db_path'] ?? $validated['database_path'] ?? 'database/database.sqlite',
            'host' => $validated['db_host'] ?? $validated['host'] ?? '127.0.0.1',
            'port' => $validated['db_port'] ?? $validated['port'] ?? 3306,
            'database' => $validated['db_database'] ?? $validated['database'] ?? 'amadeus_gds',
            'username' => $validated['db_username'] ?? 'root',
            'password' => $validated['db_password'] ?? '',
        ];

        // Test database connectivity
        $testResult = $this->installerService->testDatabase($dbConfig, createDatabase: true);
        if (! $testResult['success']) {
            $dbError = $testResult['error'] ?? 'Database connection failed.';
            if ($request->wantsJson()) {
                return response()->json(['error' => $dbError, 'database_error' => true], 422);
            }

            return back()->withErrors(['database' => $dbError]);
        }

        // 2. Configure application domain / URL and database runtime connection
        $appUrl = ! empty($validated['app_url'])
            ? rtrim($validated['app_url'], '/')
            : ($request->getSchemeAndHttpHost() ?: config('app.url', 'http://localhost:8000'));

        $this->installerService->updateAppUrl($appUrl);
        $this->installerService->configureDatabase($dbConfig);

        // Schedule .env update to run on application termination so the HTTP response finishes cleanly
        // before any server reload triggers (critical when running under `php artisan serve`).
        app()->terminating(function () use ($dbConfig, $appUrl) {
            $this->installerService->updateDatabaseEnv($dbConfig);
            $this->installerService->updateAppUrl($appUrl);
        });

        // 3. Run database migrations & seed reference catalog
        $this->installerService->runMigrationsAndSeeders();

        // 4. Create the single application user account (only account created)
        $user = $this->installerService->createUser([
            'name' => $validated['name'],
            'username' => $validated['username'],
            'email' => $validated['email'],
            'password' => $validated['password'],
            'office_id' => ! empty($validated['office_id']) ? strtoupper(trim($validated['office_id'])) : 'LON1A0980',
            'agent_id' => ! empty($validated['agent_id']) ? strtoupper(trim($validated['agent_id'])) : '1234AB',
        ]);

        // 5. Mark installation as completed (locks the installer)
        $this->installerService->markInstalled($user, $dbDriver);

        // 6. Authenticate the new user
        Auth::login($user, true);
        $request->session()->regenerate();

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Amadus Platform installed successfully. Installer is now locked.',
                'app_url' => $appUrl,
                'database' => [
                    'driver' => $dbDriver,
                ],
                'user' => [
                    'id' => $user->id,
                    'username' => $user->username,
                    'email' => $user->email,
                    'office_id' => $user->office_id,
                    'agent_id' => $user->agent_id,
                ],
                'redirect' => '/dashboard',
            ]);
        }

        return redirect('/dashboard')->with('success', 'Installation completed successfully! Welcome, '.$user->name.'.');
    }

    /**
     * Determine if the application has already been installed or provisioned.
     */
    protected function isAlreadyProvisioned(): bool
    {
        if ($this->installerService->isInstalled()) {
            return true;
        }

        try {
            return Schema::hasTable('users') && User::query()->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Reject values containing control characters (CR/LF/…) to prevent .env injection.
     */
    protected function noControlCharsRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_string($value) && preg_match('/[\x00-\x1F\x7F]/', $value)) {
                $fail("The {$attribute} field contains invalid characters.");
            }
        };
    }
}
