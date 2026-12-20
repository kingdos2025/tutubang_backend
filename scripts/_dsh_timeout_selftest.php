<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$ts = date('YmdHis').'-'.bin2hex(random_bytes(3));
$userId = null;
$price = null;
$low = null;

try {
    $price = App\Models\AiModelPrice::create([
        'model_type' => 'chat',
        'model' => 'DSH-TIMEOUT-SELFTEST-'.$ts,
        'provider' => 'selftest',
        'input_price' => 10,
        'output_price' => 50,
        'is_active' => true,
        'notes' => 'temporary self test',
    ]);

    $user = App\Models\User::create([
        'name' => 'TimeoutSelfTest',
        'email' => 'timeout.selftest.'.$ts.'@example.com',
        'password' => 'Test@123456',
        'tenant_id' => 1,
        'role' => 'user',
        'status' => 'active',
        'invite_code' => 'ts'.Illuminate\Support\Str::lower(Illuminate\Support\Str::random(8)),
        'level' => 1,
        'level_name' => '初入朱门',
    ]);
    $userId = $user->id;
    App\Models\UserProfile::firstOrCreate(['user_id' => $user->id], ['display_name' => $user->name]);
    App\Models\WalletAccount::firstOrCreate(['user_id' => $user->id]);

    $walletService = app(App\Services\WalletService::class);
    $walletService->credit($user, 'coins', 5000, 'admin_adjust', 'selftest', $user->id, 'timeout selftest coins');
    $billing = app(App\Services\BillingService::class);

    $hold1 = $billing->holdTokenUsage($user->fresh(), $price->model, 'chat', [['role' => 'user', 'content' => 'hello timeout test']], 1024, 'selftest:1:'.$ts, 'chat', ['provider' => 'selftest']);
    $record1 = $billing->settleTimeout($hold1->id, ['input_tokens' => 1000, 'output_tokens' => 500, 'cached_input_tokens' => 0, 'cache_write_tokens' => 0, 'reasoning_tokens' => 0], 'selftest timeout 1000');
    echo json_encode([
        'test' => 'timeout_input_1000',
        'held_points' => $hold1->held_coins + $hold1->held_diamonds,
        'status' => $record1->status,
        'usage_source' => $record1->usage_source,
        'raw_points' => $record1->raw_points,
        'rounded_points' => $record1->rounded_points,
        'charged_coins' => $record1->charged_coins,
        'charged_diamonds' => $record1->charged_diamonds,
        'total_tokens' => $record1->total_tokens,
        'uncovered_points' => $record1->uncovered_points,
    ], JSON_UNESCAPED_UNICODE).PHP_EOL;

    $hold2 = $billing->holdTokenUsage($user->fresh(), $price->model, 'chat', [['role' => 'user', 'content' => 'hello timeout test']], 1024, 'selftest:2:'.$ts, 'chat', ['provider' => 'selftest']);
    $record2 = $billing->settleTimeout($hold2->id, ['input_tokens' => 2000, 'output_tokens' => 500], 'selftest timeout 2000');
    echo json_encode([
        'test' => 'timeout_input_2000_over_hold',
        'held_points' => $hold2->held_coins + $hold2->held_diamonds,
        'status' => $record2->status,
        'raw_points' => $record2->raw_points,
        'rounded_points' => $record2->rounded_points,
        'charged_coins' => $record2->charged_coins,
        'charged_diamonds' => $record2->charged_diamonds,
        'total_tokens' => $record2->total_tokens,
        'uncovered_points' => $record2->uncovered_points,
    ], JSON_UNESCAPED_UNICODE).PHP_EOL;

    $low = App\Models\AiModelPrice::create([
        'model_type' => 'chat',
        'model' => 'DSH-TIMEOUT-LOW-'.$ts,
        'provider' => 'selftest',
        'input_price' => 0.01,
        'output_price' => 0.01,
        'is_active' => true,
        'notes' => 'temporary low price self test',
    ]);
    $hold3 = $billing->holdTokenUsage($user->fresh(), $low->model, 'chat', [['role' => 'user', 'content' => 'x']], 1024, 'selftest:3:'.$ts, 'chat', ['provider' => 'selftest']);
    echo json_encode([
        'test' => 'low_price_hold_floor',
        'held_points' => $hold3->held_coins + $hold3->held_diamonds,
        'held_coins' => $hold3->held_coins,
        'held_diamonds' => $hold3->held_diamonds,
    ], JSON_UNESCAPED_UNICODE).PHP_EOL;
    $record3 = $billing->settleTimeout($hold3->id, ['input_tokens' => 10, 'output_tokens' => 0], 'selftest timeout low');
    echo json_encode([
        'test' => 'low_price_timeout',
        'raw_points' => $record3->raw_points,
        'rounded_points' => $record3->rounded_points,
        'charged_coins' => $record3->charged_coins,
        'uncovered_points' => $record3->uncovered_points,
    ], JSON_UNESCAPED_UNICODE).PHP_EOL;

    $wallet = App\Models\WalletAccount::where('user_id', $user->id)->first();
    echo json_encode([
        'test' => 'wallet_after',
        'coins' => $wallet->coins,
        'diamonds' => $wallet->diamonds,
        'locked_coins' => $wallet->locked_coins,
        'locked_diamonds' => $wallet->locked_diamonds,
    ], JSON_UNESCAPED_UNICODE).PHP_EOL;

    App\Models\AiBillingRecord::where('user_id', $user->id)->delete();
    App\Models\WalletTransaction::where('user_id', $user->id)->delete();
    App\Models\CoinLot::where('user_id', $user->id)->delete();
    App\Models\UserProfile::where('user_id', $user->id)->delete();
    App\Models\WalletAccount::where('user_id', $user->id)->delete();
    $user->forceDelete();
    $price->delete();
    $low->delete();
    echo "SELFTEST_DONE\n";
} catch (Throwable $e) {
    echo 'SELFTEST_ERROR '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine().PHP_EOL;
    try {
        if ($userId) {
            App\Models\AiBillingRecord::where('user_id', $userId)->delete();
            App\Models\WalletTransaction::where('user_id', $userId)->delete();
            App\Models\CoinLot::where('user_id', $userId)->delete();
            App\Models\UserProfile::where('user_id', $userId)->delete();
            App\Models\WalletAccount::where('user_id', $userId)->delete();
            App\Models\User::whereKey($userId)->forceDelete();
        }
        if ($price) {
            $price->delete();
        }
        if ($low) {
            $low->delete();
        }
    } catch (Throwable $ignored) {
    }
    exit(1);
}
