<?php

namespace Tests\Feature;

use App\Business;
use App\Product;
use App\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DatabaseMigrationControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        URL::forceRootUrl('http://localhost');
        $_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $_SERVER['HTTP_USER_AGENT'] = $_SERVER['HTTP_USER_AGENT'] ?? 'PHPUnit';
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    public function test_admin_can_view_migrations_page_and_run_migrations_and_clear_cache()
    {
        $business = Business::first();
        $user = $business ? User::where('business_id', $business->id)->first() : null;

        if (! $business || ! $user) {
            $this->markTestSkipped('Insufficient seed data.');
        }

        $adminRole = Role::firstOrCreate(['name' => 'Admin#' . $business->id, 'guard_name' => 'web']);
        if (! $user->hasRole($adminRole->name)) {
            $user->assignRole($adminRole->name);
        }

        $response = $this->actingAs($user)
            ->get(route('system.migrations.index'));

        $response->assertStatus(200);
        $response->assertSee('Database Migrations');
        $response->assertSee('Run Pending Migrations');
        $response->assertSee('2026_12_08_090001_create_monthly_volume_discount_tables');

        Artisan::shouldReceive('call')
            ->once()
            ->with('migrate', ['--force' => true])
            ->andReturn(0);
        Artisan::shouldReceive('output')
            ->once()
            ->andReturn('INFO  Nothing to migrate.');

        $runResponse = $this->actingAs($user)
            ->post(route('system.migrations.run'));

        $runResponse->assertRedirect(route('system.migrations.index'));
        $runResponse->assertSessionHas('migration_output', 'INFO  Nothing to migrate.');

        Artisan::shouldReceive('call')
            ->once()
            ->with('optimize:clear')
            ->andReturn(0);
        Artisan::shouldReceive('output')
            ->once()
            ->andReturn('INFO  Clearing cached bootstrap files.');

        $cacheResponse = $this->actingAs($user)
            ->post(route('system.migrations.clear_cache'));

        $cacheResponse->assertRedirect(route('system.migrations.index'));
        $cacheResponse->assertSessionHas('migration_output', 'INFO  Clearing cached bootstrap files.');
    }

    public function test_unauthorized_user_receives_403_on_migrations_endpoint()
    {
        $business = Business::first();
        if (! $business) {
            $this->markTestSkipped('No business record.');
        }

        $nonAdmin = User::create([
            'surname' => 'Mr',
            'first_name' => 'Cashier',
            'last_name' => 'User',
            'username' => 'cashier_mig_' . uniqid(),
            'email' => 'cashier_mig_' . uniqid() . '@example.com',
            'password' => bcrypt('secret123'),
            'business_id' => $business->id,
            'user_type' => 'user',
        ]);

        $response = $this->actingAs($nonAdmin)
            ->get(route('system.migrations.index'));

        $response->assertStatus(403);
    }

    public function test_product_edit_loads_cleanly_with_schema_guard()
    {
        $business = Business::first();
        $user = $business ? User::where('business_id', $business->id)->first() : null;
        $product = $business ? Product::where('business_id', $business->id)->first() : null;

        if (! $business || ! $user || ! $product) {
            $this->markTestSkipped('Insufficient seed data.');
        }

        $adminRole = Role::firstOrCreate(['name' => 'Admin#' . $business->id, 'guard_name' => 'web']);
        if (! $user->hasRole($adminRole->name)) {
            $user->assignRole($adminRole->name);
        }

        $response = $this->actingAs($user)
            ->get('/products/' . $product->id . '/edit');

        $response->assertStatus(200);
        $response->assertSee('Monthly Volume Discount Tiers');
    }

    public function test_product_view_modal_displays_in_stock_serial_numbers()
    {
        $business = Business::first();
        $user = $business ? User::where('business_id', $business->id)->first() : null;
        $product = $business
            ? Product::where('business_id', $business->id)->where('enable_serial_number', 1)->first()
            : null;

        if (! $business || ! $user || ! $product) {
            $this->markTestSkipped('Insufficient serial-tracked product data.');
        }

        $adminRole = Role::firstOrCreate(['name' => 'Admin#' . $business->id, 'guard_name' => 'web']);
        if (! $user->hasRole($adminRole->name)) {
            $user->assignRole($adminRole->name);
        }

        $response = $this->actingAs($user)
            ->get('/products/view/' . $product->id);

        $response->assertStatus(200);
        $response->assertSee('Serial Numbers');
        $response->assertSee('In Stock:');

        $stockDetailsResponse = $this->actingAs($user)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->get('/reports/stock-report?for=view_product&product_id=' . $product->id);

        $stockDetailsResponse->assertStatus(200);
        $stockDetailsResponse->assertSee('Current stock');
    }
}
