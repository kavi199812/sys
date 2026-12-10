<?php

namespace App\Http\Controllers;

use App\Utils\Util;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Log;

class DatabaseMigrationController extends Controller
{
    /**
     * Common utility instance.
     *
     * @var \App\Utils\Util
     */
    protected $commonUtil;

    public function __construct(Util $commonUtil)
    {
        $this->commonUtil = $commonUtil;
    }

    /**
     * Authorize admin / settings / backup managers to view or run migrations.
     */
    protected function authorizeMigrationAccess(): void
    {
        $user = auth()->user();
        if (empty($user)) {
            abort(403, 'Unauthorized action.');
        }

        if (
            ! $this->commonUtil->is_admin($user) &&
            ! $user->can('business_settings.access') &&
            ! $user->can('backup')
        ) {
            abort(403, 'Unauthorized action.');
        }
    }

    /**
     * Show pending and applied database migrations with a one-click Run button.
     */
    public function index()
    {
        $this->authorizeMigrationAccess();

        $migrator = app('migrator');
        $paths = array_unique(array_merge($migrator->paths(), [database_path('migrations')]));
        $files = $migrator->getMigrationFiles($paths);

        $migrationsTable = config('database.migrations', 'migrations');
        $ran = Schema::hasTable($migrationsTable)
            ? $migrator->getRepository()->getRan()
            : [];

        $pendingMigrations = array_values(array_diff(array_keys($files), $ran));
        $appliedMigrations = array_reverse($ran);

        return view('system.migrations', compact('pendingMigrations', 'appliedMigrations'));
    }

    /**
     * Execute pending Laravel migrations (`php artisan migrate --force`).
     */
    public function run(Request $request)
    {
        $this->authorizeMigrationAccess();

        $notAllowed = $this->commonUtil->notAllowedInDemo();
        if (! empty($notAllowed)) {
            return $notAllowed;
        }

        try {
            @ini_set('max_execution_time', 120);
            DB::disableQueryLog();

            Artisan::call('migrate', ['--force' => true]);
            $artisanOutput = trim(Artisan::output());

            Log::info('Database migrations executed via Admin UI by user #' . auth()->id() . "\n" . $artisanOutput);

            $status = [
                'success' => 1,
                'msg' => __('lang_v1.migrations_executed_successfully'),
            ];

            return redirect()
                ->route('system.migrations.index')
                ->with('status', $status)
                ->with('migration_output', $artisanOutput);
        } catch (\Throwable $e) {
            Log::error('Database migration failed via Admin UI: ' . $e->getMessage());

            $status = [
                'success' => 0,
                'msg' => $e->getMessage(),
            ];

            return redirect()
                ->route('system.migrations.index')
                ->with('status', $status)
                ->with('migration_output', $e->getMessage());
        }
    }

    /**
     * Clear compiled route/config/view/application caches after deployment.
     */
    public function clearCache(Request $request)
    {
        $this->authorizeMigrationAccess();

        $notAllowed = $this->commonUtil->notAllowedInDemo();
        if (! empty($notAllowed)) {
            return $notAllowed;
        }

        try {
            Artisan::call('optimize:clear');
            $artisanOutput = trim(Artisan::output());

            return redirect()
                ->route('system.migrations.index')
                ->with('status', [
                    'success' => 1,
                    'msg' => __('lang_v1.cache_cleared_successfully'),
                ])
                ->with('migration_output', $artisanOutput);
        } catch (\Throwable $e) {
            return redirect()
                ->route('system.migrations.index')
                ->with('status', [
                    'success' => 0,
                    'msg' => $e->getMessage(),
                ]);
        }
    }
}
