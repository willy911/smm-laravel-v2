<?php

namespace Tests\Feature;

use App\Models\Deposit\Deposit;
use App\Models\User\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CallbackSignatureTest extends TestCase
{

    private User $user;

    private Deposit $deposit;

    private string $tripayPrivateKey = 'test-tripay-private-key';

    private string $tripayCallbackPath = '/callback/test-tripay-rahasia';

    /**
     * Fallback config/app.php tidak memuat gateway flazpay, sehingga boot
     * aplikasi di environment testing gagal saat routes/callback.php
     * membaca ->flazpay. Timpa payment_gateway di config sebelum kernel
     * bootstrap penuh: di sqlite :memory: tabel configs belum ada, jadi
     * AppServiceProvider jatuh ke fallback config('app.jhonroot') — dengan
     * override ini registrasi route callback memakai prefix flazpay dan
     * kredensial Tripay versi test. Workaround ini hanya hidup di test ini.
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
                'private_key' => $this->tripayPrivateKey,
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
        // Buat hanya tabel yang disentuh jalur callback Tripay ini.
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
            'username' => 'callback-sig-user',
            'full_name' => 'Callback Sig User',
            'whatsapp' => '081200000001',
            'email' => 'callback-sig@example.test',
            'password' => Hash::make('password'),
            'balance' => 100,
            'commission' => 0,
            'api' => ['api_key' => 'test-api-key', 'secret_key' => '', 'whitelist_ip' => ''],
            'notification' => ['order' => ['email' => 0], 'deposit' => ['email' => 0], 'ticket' => ['email' => 0]],
        ]);

        $this->deposit = Deposit::create([
            'user_id' => $this->user->id,
            'payment_method_id' => 1,
            'payment_method_name' => 'Tripay QRIS',
            'amount' => 1,
            'bonus' => 0,
            'admin_fee' => 0,
            'unique_code' => 0,
            'total_payment' => 1,
            'total_balance' => 1,
            'kurs_rate' => 16000,
            'status' => 'pending',
            'payment_gateway_payment_id' => 'TRIPAYREF123',
            'initial_balance' => 100,
            'final_balance' => 100,
        ]);
    }

    public function test_tripay_callback_without_valid_signature_does_not_credit(): void
    {
        $payload = [
            'merchant_ref' => 'TRIPAYREF123',
            'status' => 'PAID',
            'amount' => 16000,
        ];
        $raw = json_encode($payload);

        $response = $this->call(
            'POST',
            $this->tripayCallbackPath,
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CALLBACK_SIGNATURE' => 'invalid-signature',
            ],
            $raw
        );

        $response->assertStatus(403);
        $response->assertJson(['success' => false]);

        $this->assertSame('pending', Deposit::find($this->deposit->id)->status);
        $this->assertEqualsWithDelta(100.0, (float) User::find($this->user->id)->balance, 0.0001);
    }

    public function test_tripay_callback_with_valid_signature_credits_balance(): void
    {
        $payload = [
            'merchant_ref' => 'TRIPAYREF123',
            'status' => 'PAID',
            'amount' => 16000,
        ];
        $raw = json_encode($payload);
        $signature = hash_hmac('sha256', $raw, $this->tripayPrivateKey);

        $response = $this->call(
            'POST',
            $this->tripayCallbackPath,
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CALLBACK_SIGNATURE' => $signature,
            ],
            $raw
        );

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);

        $this->assertSame('success', Deposit::find($this->deposit->id)->status);
        $this->assertEqualsWithDelta(101.0, (float) User::find($this->user->id)->balance, 0.0001);
        $this->assertDatabaseHas('user_balance_logs', [
            'user_id' => $this->user->id,
            'type' => 'credit',
            'category' => 'deposit',
        ]);
    }

    public function test_tripay_callback_with_mismatched_nominal_does_not_credit(): void
    {
        $payload = [
            'merchant_ref' => 'TRIPAYREF123',
            'status' => 'PAID',
            'amount' => 9999,
        ];
        $raw = json_encode($payload);
        $signature = hash_hmac('sha256', $raw, $this->tripayPrivateKey);

        $response = $this->call(
            'POST',
            $this->tripayCallbackPath,
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CALLBACK_SIGNATURE' => $signature,
            ],
            $raw
        );

        $response->assertStatus(200);
        $response->assertJson(['success' => false]);

        $this->assertSame('pending', Deposit::find($this->deposit->id)->status);
        $this->assertEqualsWithDelta(100.0, (float) User::find($this->user->id)->balance, 0.0001);
    }
}
