<?php

namespace Tests\Feature;

use App\Models\Deposit\Deposit;
use App\Models\User\User;
use App\Models\User\UserBalanceLog;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class FlazpayCallbackTest extends TestCase
{
    private User $user;

    /**
     * Fallback config/app.php tidak memuat gateway flazpay, sehingga boot
     * aplikasi di environment testing gagal saat routes/callback.php
     * membaca ->flazpay. Timpa payment_gateway di config sebelum kernel
     * bootstrap penuh: di sqlite :memory: tabel configs belum ada, jadi
     * AppServiceProvider jatuh ke fallback config('app.jhonroot') — dengan
     * override ini registrasi route callback memakai prefix flazpay dan
     * kredensial Flazpay versi test. Workaround ini hanya hidup di test ini.
     */
    public function createApplication()
    {
        $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';

        $app->booting(function () {
            $gateway = json_decode((string) config('app.jhonroot.payment_gateway'));
            if (!is_object($gateway)) {
                $gateway = (object) [];
            }
            $gateway->paydisini = (object) [
                'api_key' => 'test-paydisini-key',
                'merchant_id' => '',
                'prefix_callback_url' => 'test-paydisini-rahasia',
            ];
            $gateway->tripay = (object) [
                'api_key' => '',
                'merchant_id' => 'T123',
                'private_key' => 'test-tripay-private-key',
                'prefix_callback_url' => 'test-tripay-rahasia',
            ];
            $gateway->tokopay = (object) [
                'merchant_id' => 'TOK123',
                'secret_key' => 'test-tokopay-secret',
                'prefix_callback_url' => 'test-tokopay-rahasia',
            ];
            $gateway->duitku = $gateway->duitku ?? (object) [
                'api_key' => '',
                'merchant_id' => '',
                'prefix_callback_url' => 'test-duitku-rahasia',
            ];
            $gateway->midtrans = (object) [
                'server_key' => 'test-midtrans-server-key',
                'prefix_callback_url' => 'test-midtrans-rahasia',
            ];
            $gateway->flazpay = (object) [
                'merchant_id' => 'F123',
                'client_id' => 'test-flazpay-client',
                'client_secret' => 'test-flazpay-secret',
                'prefix_callback_url' => 'test-flazpay-rahasia',
            ];
            config(['app.jhonroot.payment_gateway' => json_encode($gateway)]);
        });

        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        // RefreshDatabase tidak dipakai: migration repo memuat SQL spesifik
        // MySQL (ALTER ... MODIFY ENUM) yang gagal di sqlite testing.
        // Buat hanya tabel yang disentuh jalur callback Flazpay ini.
        // Tanpa RefreshDatabase, binding 'request' (biasanya dipasang
        // SetRequestForConsole saat artisan jalan) belum ada; url() di
        // test client membutuhkannya.
        $this->app->instance('request', Request::create('http://localhost'));

        Cache::put('locales', collect(), now()->addHours(6));
        Cache::put('website_news', collect(), now()->addHours(6));
        Cache::put('website_sitemaps', collect(), now()->addHours(6));

        Schema::dropIfExists('user_balance_logs');
        Schema::dropIfExists('deposits');
        Schema::dropIfExists('users');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('locale_id')->nullable();
            $table->unsignedBigInteger('user_group_id')->nullable();
            $table->string('username', 50)->unique();
            $table->string('full_name', 100);
            $table->string('whatsapp', 30)->unique();
            $table->string('telegram', 30)->nullable();
            $table->string('email', 100)->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->decimal('balance', 15, 8)->default(0);
            $table->decimal('commission', 15, 8)->default(0);
            $table->string('referral_code', 50)->nullable()->unique();
            $table->unsignedBigInteger('referred_by')->nullable();
            $table->json('api')->nullable();
            $table->json('notification')->nullable();
            $table->rememberToken()->nullable();
            $table->boolean('status')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('deposits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('payment_method_id')->nullable();
            $table->string('payment_method_name')->nullable();
            $table->string('sender')->nullable();
            $table->decimal('amount', 15, 8)->default(0);
            $table->decimal('bonus', 15, 8)->default(0);
            $table->decimal('admin_fee', 15, 8)->default(0);
            $table->decimal('unique_code', 15, 8)->default(0);
            $table->decimal('total_payment', 15, 8)->default(0);
            $table->decimal('total_balance', 15, 8)->default(0);
            $table->decimal('kurs_rate', 14, 6)->nullable();
            $table->boolean('is_manual')->default(false);
            $table->string('status')->default('pending');
            $table->text('payment_information')->nullable();
            $table->string('payment_gateway_payment_id')->nullable();
            $table->string('payment_gateway_payment_token')->nullable();
            $table->string('payment_gateway_checkout_url')->nullable();
            $table->json('payment_gateway_api_log')->nullable();
            $table->string('ip_address')->nullable();
            $table->string('user_agent')->nullable();
            $table->decimal('initial_balance', 15, 8)->default(0);
            $table->decimal('final_balance', 15, 8)->default(0);
            $table->timestamps();
        });

        Schema::create('user_balance_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('type')->default('debit');
            $table->string('category');
            $table->decimal('amount', 15, 8)->default(0);
            $table->string('content_key')->nullable();
            $table->json('content_params')->nullable();
            $table->decimal('initial_balance', 15, 8)->default(0);
            $table->decimal('final_balance', 15, 8)->default(0);
            $table->timestamp('created_at')->nullable();
        });

        $this->user = User::create([
            'locale_id' => 1,
            'user_group_id' => 1,
            'username' => 'flazpay-callback-user',
            'full_name' => 'Flazpay Callback User',
            'whatsapp' => '081200000002',
            'email' => 'flazpay-callback@example.test',
            'password' => Hash::make('password'),
            'balance' => 100,
            'commission' => 0,
            'referred_by' => null,
            'api' => ['api_key' => 'test-api-key', 'secret_key' => '', 'whitelist_ip' => ''],
            'notification' => ['order' => ['email' => 0], 'deposit' => ['email' => 0], 'ticket' => ['email' => 0]],
        ]);
    }

    private function createDeposit(array $overrides = []): Deposit
    {
        return Deposit::create(array_merge([
            'user_id' => $this->user->id,
            'payment_method_id' => 1,
            'payment_method_name' => 'Flazpay QRIS',
            'amount' => 1,
            'bonus' => 0,
            'admin_fee' => 0,
            'unique_code' => 0,
            'total_payment' => 1,
            'total_balance' => 1.5,
            'kurs_rate' => 16000,
            'status' => 'pending',
            'payment_gateway_payment_id' => '01ULIDTEST0000000000000000',
            'payment_gateway_payment_token' => 'FP-TOKEN-123',
            'initial_balance' => 100,
            'final_balance' => 100,
        ], $overrides));
    }

    private function postCallback(array $payload): TestResponse
    {
        $signature = md5('F123' . 'test-flazpay-client' . 'test-flazpay-secret' . $payload['unique_code'] . 'CallbackStatus');

        return $this->post('/callback/test-flazpay-rahasia', array_merge([
            'mid' => 'F123',
            'client_id' => 'test-flazpay-client',
            'client_secret' => 'test-flazpay-secret',
            'pay_id' => 'FP-07072025e6bd9b3f5a1a4',
        ], $payload, [
            'signature' => $signature,
        ]));
    }

    public function test_paid_callback_with_token_unique_code_credits_balance(): void
    {
        $deposit = $this->createDeposit();

        $response = $this->postCallback([
            'unique_code' => 'FP-TOKEN-123',
            'status' => 'paid',
        ]);

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);

        $this->assertSame('success', Deposit::find($deposit->id)->status);
        $this->assertEqualsWithDelta(101.5, (float) User::find($this->user->id)->balance, 0.0001);
        $this->assertDatabaseHas('user_balance_logs', [
            'user_id' => $this->user->id,
            'type' => 'credit',
            'category' => 'deposit',
        ]);
        $log = UserBalanceLog::where('user_id', $this->user->id)->where('category', 'deposit')->first();
        $this->assertNotNull($log);
        $this->assertEqualsWithDelta(1.5, (float) $log->amount, 0.0001);
        $this->assertEqualsWithDelta(100.0, (float) $log->initial_balance, 0.0001);
        $this->assertEqualsWithDelta(101.5, (float) $log->final_balance, 0.0001);
    }

    public function test_paid_callback_with_payment_id_unique_code_credits_balance(): void
    {
        $deposit = $this->createDeposit([
            'payment_gateway_payment_id' => '01ULIDTEST0000000000000000',
            'payment_gateway_payment_token' => 'FP-OTHER-TOKEN',
        ]);

        $response = $this->postCallback([
            'unique_code' => '01ULIDTEST0000000000000000',
            'status' => 'paid',
        ]);

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);

        $this->assertSame('success', Deposit::find($deposit->id)->status);
        $this->assertEqualsWithDelta(101.5, (float) User::find($this->user->id)->balance, 0.0001);
        $this->assertDatabaseHas('user_balance_logs', [
            'user_id' => $this->user->id,
            'type' => 'credit',
            'category' => 'deposit',
        ]);
    }

    public function test_failed_callback_cancels_deposit_without_crediting(): void
    {
        $deposit = $this->createDeposit();

        $response = $this->postCallback([
            'unique_code' => 'FP-TOKEN-123',
            'status' => 'failed',
        ]);

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);

        $this->assertSame('canceled', Deposit::find($deposit->id)->status);
        $this->assertEqualsWithDelta(100.0, (float) User::find($this->user->id)->balance, 0.0001);
        $this->assertSame(0, UserBalanceLog::count());
    }

    public function test_expired_callback_expires_deposit_without_crediting(): void
    {
        $deposit = $this->createDeposit();

        $response = $this->postCallback([
            'unique_code' => 'FP-TOKEN-123',
            'status' => 'expired',
        ]);

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);

        $this->assertSame('expired', Deposit::find($deposit->id)->status);
        $this->assertEqualsWithDelta(100.0, (float) User::find($this->user->id)->balance, 0.0001);
        $this->assertSame(0, UserBalanceLog::count());
    }

    public function test_legacy_success_alias_still_credits(): void
    {
        $deposit = $this->createDeposit();

        $response = $this->postCallback([
            'unique_code' => 'FP-TOKEN-123',
            'status' => 'Success',
        ]);

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);

        $this->assertSame('success', Deposit::find($deposit->id)->status);
        $this->assertEqualsWithDelta(101.5, (float) User::find($this->user->id)->balance, 0.0001);
        $this->assertDatabaseHas('user_balance_logs', [
            'user_id' => $this->user->id,
            'type' => 'credit',
            'category' => 'deposit',
        ]);
    }

    public function test_invalid_signature_is_rejected_without_side_effects(): void
    {
        $deposit = $this->createDeposit();

        $response = $this->post('/callback/test-flazpay-rahasia', [
            'mid' => 'F123',
            'client_id' => 'test-flazpay-client',
            'client_secret' => 'test-flazpay-secret',
            'pay_id' => 'FP-07072025e6bd9b3f5a1a4',
            'unique_code' => 'FP-TOKEN-123',
            'status' => 'paid',
            'signature' => md5('wrong-signature'),
        ]);

        $response->assertStatus(200);
        $response->assertJson(['success' => false]);

        $this->assertSame('pending', Deposit::find($deposit->id)->status);
        $this->assertEqualsWithDelta(100.0, (float) User::find($this->user->id)->balance, 0.0001);
        $this->assertSame(0, UserBalanceLog::count());
    }

    public function test_duplicate_paid_callback_credits_only_once(): void
    {
        $deposit = $this->createDeposit();

        $first = $this->postCallback([
            'unique_code' => 'FP-TOKEN-123',
            'status' => 'paid',
        ]);
        $second = $this->postCallback([
            'unique_code' => 'FP-TOKEN-123',
            'status' => 'paid',
        ]);

        $first->assertStatus(200);
        $first->assertJson(['success' => true]);
        $second->assertStatus(200);
        $second->assertJson(['success' => true]);

        $this->assertSame('success', Deposit::find($deposit->id)->status);
        $this->assertEqualsWithDelta(101.5, (float) User::find($this->user->id)->balance, 0.0001);
        $this->assertSame(1, UserBalanceLog::where('user_id', $this->user->id)->where('category', 'deposit')->count());
        $this->assertSame(1, UserBalanceLog::count());
    }

    public function test_unknown_unique_code_returns_false_without_changes(): void
    {
        $deposit = $this->createDeposit();

        $response = $this->postCallback([
            'unique_code' => 'UNKNOWN-CODE',
            'status' => 'paid',
        ]);

        $response->assertStatus(200);
        $response->assertJson(['success' => false]);

        $this->assertSame('pending', Deposit::find($deposit->id)->status);
        $this->assertEqualsWithDelta(100.0, (float) User::find($this->user->id)->balance, 0.0001);
        $this->assertSame(0, UserBalanceLog::count());
    }

    public function test_unknown_status_keeps_deposit_pending_and_reports_found(): void
    {
        $deposit = $this->createDeposit();

        $response = $this->postCallback([
            'unique_code' => 'FP-TOKEN-123',
            'status' => 'pending',
        ]);

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);

        $this->assertSame('pending', Deposit::find($deposit->id)->status);
        $this->assertEqualsWithDelta(100.0, (float) User::find($this->user->id)->balance, 0.0001);
        $this->assertSame(0, UserBalanceLog::count());
    }
}
