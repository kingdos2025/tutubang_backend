<?php

use App\Http\Controllers\Api\V1\Admin\UserController as AdminUserController;
use App\Http\Controllers\Api\V1\Admin\WalletTransactionController as AdminWalletTransactionController;
use App\Http\Controllers\Api\V1\Admin\MediaUploadController as AdminMediaUploadController;
use App\Http\Controllers\Api\V1\Admin\BillingRecordController as AdminBillingRecordController;
use App\Http\Controllers\Api\V1\AchievementController;
use App\Http\Controllers\Api\V1\Admin\ChatController as AdminChatController;
use App\Http\Controllers\Api\V1\Admin\ChatDebuggerController;
use App\Http\Controllers\Api\V1\Admin\ImagePromptSettingController;
use App\Http\Controllers\Api\V1\Admin\CharacterTaxonomyController as AdminCharacterTaxonomyController;
use App\Http\Controllers\Api\V1\Admin\CharacterPlayGuideController as AdminCharacterPlayGuideController;
use App\Http\Controllers\Api\V1\AdminAuditLogController;
use App\Http\Controllers\Api\V1\AdminTaskController;
use App\Http\Controllers\Api\V1\ApiConnectionController;
use App\Http\Controllers\Api\V1\ApiProviderController;
use App\Http\Controllers\Api\V1\AmbassadorController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CharacterController;
use App\Http\Controllers\Api\V1\CharacterVoiceController;
use App\Http\Controllers\Api\V1\ChatOutfitController;
use App\Http\Controllers\Api\V1\ChatController;
use App\Http\Controllers\Api\V1\CommunityController;
use App\Http\Controllers\Api\V1\CreativeRunController;
use App\Http\Controllers\Api\V1\GenerationController;
use App\Http\Controllers\Api\V1\MembershipPlanController;
use App\Http\Controllers\Api\V1\MessageCreationController;
use App\Http\Controllers\Api\V1\ModelPresetController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\OutfitController;
use App\Http\Controllers\Api\V1\PaymentChannelController;
use App\Http\Controllers\Api\V1\PluginController;
use App\Http\Controllers\Api\V1\PreferenceController;
use App\Http\Controllers\Api\V1\PromptTemplateController;
use App\Http\Controllers\Api\V1\PublicController;
use App\Http\Controllers\Api\V1\TagController;
use App\Http\Controllers\Api\V1\TaskController;
use App\Http\Controllers\Api\V1\TaxonomyController;
use App\Http\Controllers\Api\V1\WalletController;
use App\Http\Controllers\Api\V1\WorldBookController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * 校验部署维护接口的密钥。
 *
 * DEPLOY_KEY 未配置时一律拒绝（默认关闭），
 * 配置后要求请求头 X-Deploy-Key 与之完全一致（时间安全比较）。
 */
$deployKeyValid = function (Request $request): bool {
    $expected = (string) config('deploy.key', '');
    if ($expected === '') {
        return false;
    }

    $provided = (string) $request->header('X-Deploy-Key', '');

    return $provided !== '' && hash_equals($expected, $provided);
};

Route::prefix('v1')->group(function () use ($deployKeyValid): void {
    Route::prefix('auth')->group(function (): void {
        Route::post('register/code', [AuthController::class, 'sendRegisterCode']);
        Route::post('register', [AuthController::class, 'register']);
        Route::post('login', [AuthController::class, 'login']);

        Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
            Route::post('logout', [AuthController::class, 'logout']);
            Route::get('me', [AuthController::class, 'me']);
            Route::get('tenants', [AuthController::class, 'tenants']);
        });
    });

    // 公开只读接口（游客可访问）：首页预览角色，无需登录即可浏览。
    // 写操作与任何用户数据仍全部走 auth:sanctum 组内。
    Route::prefix('public')->group(function (): void {
        Route::get('characters', [PublicController::class, 'characters']);
        Route::get('characters/{id}', [PublicController::class, 'character']);
        Route::get('tags', [PublicController::class, 'tags']);
        Route::get('taxonomy', [TaxonomyController::class, 'index']);
    });

    Route::middleware(['auth:sanctum', 'active'])->group(function () use ($deployKeyValid): void {
        Route::get('tags', [CharacterController::class, 'tags']);
        Route::post('characters/import', [CharacterController::class, 'import']);
        Route::post('characters/batch-delete', [CharacterController::class, 'batchDestroy']);
        Route::post('characters/{character}/publish', [CharacterController::class, 'publish']);
        Route::post('characters/{character}/unpublish', [CharacterController::class, 'unpublish']);
        Route::get('characters/{character}/voice', [CharacterVoiceController::class, 'show']);
        Route::put('characters/{character}/voice', [CharacterVoiceController::class, 'update']);
        Route::apiResource('characters', CharacterController::class);

        // 普通登录用户的图片上传（目前开放角色卡封面 / 头像素材）
        Route::post('uploads/image', [AdminMediaUploadController::class, 'store']);

        Route::get('world-books/{world_book}/entries', [WorldBookController::class, 'entries']);
        Route::post('world-books/{world_book}/entries', [WorldBookController::class, 'storeEntry']);
        Route::put('world-books/{world_book}/entries/{entry}', [WorldBookController::class, 'updateEntry']);
        Route::delete('world-books/{world_book}/entries/{entry}', [WorldBookController::class, 'destroyEntry']);
        Route::post('world-books/import', [WorldBookController::class, 'import']);
        Route::apiResource('world-books', WorldBookController::class);

        Route::get('chats/{chat}/messages', [ChatController::class, 'messages']);
        Route::get('achievements', [AchievementController::class, 'index']);
        Route::post('chats/{chat}/messages', [ChatController::class, 'send']);
        Route::post('chats/{chat}/messages/{message}/translate', [MessageCreationController::class, 'translate']);
        Route::post('chats/{chat}/messages/{message}/image', [MessageCreationController::class, 'generateImage']);
        Route::post('chats/{chat}/messages/{message}/image/prompt', [MessageCreationController::class, 'compileImagePrompt']);
        Route::post('chats/{chat}/messages/{message}/voice', [MessageCreationController::class, 'generateVoice']);
        Route::post('chats/{chat}/messages/{message}/creative-runs', [CreativeRunController::class, 'store']);
        Route::get('chats/{chat}/outfit', [ChatOutfitController::class, 'show']);
        Route::put('chats/{chat}/outfit', [ChatOutfitController::class, 'update']);
        Route::post('chats/{chat}/regenerate', [ChatController::class, 'regenerate']);
        Route::delete('chats/{chat}/messages/last', [ChatController::class, 'withdrawLast']);
        Route::post('chats/{chat}/stop', [ChatController::class, 'stop']);
        Route::patch('chats/{chat}', [ChatController::class, 'updateSettings']);
        Route::put('chats/{chat}', [ChatController::class, 'updateSettings']);
        Route::delete('chats/{chat}', [ChatController::class, 'destroy']);
        Route::get('chat/options', [ChatController::class, 'options']);
        Route::apiResource('chats', ChatController::class)->only(['index', 'store', 'show']);

        Route::apiResource('membership-plans', MembershipPlanController::class);
        Route::apiResource('orders', OrderController::class)->only(['index', 'show', 'store']);
        Route::post('orders/{order}/cancel', [OrderController::class, 'cancel']);
        Route::post('orders/{order}/submit-tx', [OrderController::class, 'submitTx']);
        Route::get('payment-options', [OrderController::class, 'paymentOptions']);
        Route::get('wallet', [WalletController::class, 'show']);
        Route::get('wallet/transactions', [WalletController::class, 'transactions']);
        Route::post('wallet/adjust', [WalletController::class, 'adjust']);

        Route::get('tasks', [TaskController::class, 'index']);
        Route::post('tasks/sign-in', [TaskController::class, 'signIn']);
        Route::get('tasks/{task}/progress', [TaskController::class, 'progress']);
        Route::post('tasks/{task}/claim', [TaskController::class, 'claim']);

        Route::get('leaderboard', [CommunityController::class, 'leaderboard']);
        Route::get('authors', [CommunityController::class, 'authors']);
        Route::post('follows/{user}', [CommunityController::class, 'follow']);
        Route::delete('follows/{user}', [CommunityController::class, 'unfollow']);
        Route::post('favorites/{character}', [CommunityController::class, 'favorite']);
        Route::delete('favorites/{character}', [CommunityController::class, 'unfavorite']);
        Route::get('notifications', [CommunityController::class, 'notifications']);
        Route::put('notifications/{notification}/read', [CommunityController::class, 'markRead']);

        // AI 创作：服装库、分镜 / 漫画 / 配音运行及可恢复事件流
        Route::get('outfits', [OutfitController::class, 'index']);
        Route::post('outfits', [OutfitController::class, 'store']);
        Route::put('outfits/{outfit}', [OutfitController::class, 'update']);
        Route::delete('outfits/{outfit}', [OutfitController::class, 'destroy']);
        Route::get('creative-runs', [CreativeRunController::class, 'index']);
        Route::get('creative-runs/{run}', [CreativeRunController::class, 'show']);
        Route::post('creative-runs/{run}/generate', [CreativeRunController::class, 'generate']);
        Route::post('creative-runs/{run}/cancel', [CreativeRunController::class, 'cancel']);
        // SSE 长连接限流：防止单个用户并发开大量连接耗尽共享主机 PHP-FPM worker。
        Route::get('creative-runs/{run}/events', [CreativeRunController::class, 'events'])->middleware('throttle:20,1');
        Route::patch('creative-items/{item}', [CreativeRunController::class, 'updateItem']);

        // AI 绘图 / 语音合成（MiniMax 多模态，从 SillyTavern 迁移）
        Route::get('media/options', [GenerationController::class, 'options']);
        Route::get('images', [GenerationController::class, 'images']);
        Route::post('images/generate', [GenerationController::class, 'generateImage']);
        Route::get('voices', [GenerationController::class, 'voices']);
        Route::post('voices/generate', [GenerationController::class, 'generateVoice']);

        // 大使中心统计 / 用户偏好（设置）
        Route::get('ambassador/stats', [AmbassadorController::class, 'stats']);
        Route::get('preferences', [PreferenceController::class, 'show']);
        Route::put('preferences', [PreferenceController::class, 'update']);

        Route::prefix('admin')->middleware('admin')->group(function () use ($deployKeyValid): void {
            /*
             * 部署维护接口：本地无 PHP CLI 时，可用管理员 token 触发线上执行迁移。
             *
             * 安全要求（缺一不可）：
             *   1. 走 auth:sanctum + admin 中间组，仅管理员可访问
             *   2. 额外要求请求头 X-Deploy-Key 与环境变量 DEPLOY_KEY 一致，
             *      DEPLOY_KEY 未配置时接口直接 403（默认关闭）
             *   3. 仅接受 POST，避免被浏览器/爬虫预取触发
             *
             * 用法：
             *   curl -X POST https://<host>/api/v1/admin/_deploy/migrate \
             *        -H "Authorization: Bearer <admin-token>" \
             *        -H "X-Deploy-Key: <DEPLOY_KEY>" \
             *        -H "Accept: application/json"
             */
            Route::post('_deploy/migrate', function (Request $request) use ($deployKeyValid) {
                if (! $deployKeyValid($request)) {
                    abort(403, '部署密钥未配置或不匹配');
                }

                \Artisan::call('migrate', ['--force' => true]);

                return response()->json([
                    'ok' => true,
                    'output' => \Artisan::output(),
                ]);
            });

            Route::post('_deploy/migrate-status', function (Request $request) use ($deployKeyValid) {
                if (! $deployKeyValid($request)) {
                    abort(403, '部署密钥未配置或不匹配');
                }

                \Artisan::call('migrate:status');
                $statusOutput = \Artisan::output();

                $recent = \Illuminate\Support\Facades\DB::table('migrations')
                    ->orderByDesc('batch')
                    ->orderByDesc('id')
                    ->limit(10)
                    ->get(['id', 'migration', 'batch']);

                return response()->json([
                    'ok' => true,
                    'status_output' => $statusOutput,
                    'recent' => $recent,
                ]);
            });

            // AI 服务商账户（Base URL / 加密 API Key）与按 chat / image / tts 分型的模型目录。
            Route::apiResource('api-providers', ApiProviderController::class);
            Route::post('api-providers/{api_provider}/test', [ApiProviderController::class, 'test']);
            Route::get('api-providers/{api_provider}/models', [ApiProviderController::class, 'models']);
            Route::put('api-providers/{api_provider}/models/{model_type}', [ApiProviderController::class, 'syncModels']);

            // 已添加到平台的模型条目（仅保存类型、上游模型 ID、售价与启停）。
            Route::apiResource('api-connections', ApiConnectionController::class);
            Route::post('api-connections/{api_connection}/test', [ApiConnectionController::class, 'test']);
            Route::get('image-prompt-setting', [ImagePromptSettingController::class, 'show']);
            Route::put('image-prompt-setting', [ImagePromptSettingController::class, 'update']);
            Route::get('billing-records', [AdminBillingRecordController::class, 'index']);
            Route::apiResource('presets', ModelPresetController::class);
            Route::apiResource('prompts', PromptTemplateController::class);
            Route::apiResource('plugins', PluginController::class);
            Route::post('plugins/{plugin}/toggle', [PluginController::class, 'toggle']);
            Route::put('plugins/{plugin}/settings', [PluginController::class, 'settings']);
            Route::apiResource('payment-channels', PaymentChannelController::class);
            Route::get('tags', [TagController::class, 'index']);
            Route::apiResource('tags', TagController::class)->except(['index']);
            Route::get('taxonomy/terms', [AdminCharacterTaxonomyController::class, 'terms']);
            Route::put('characters/{character}/taxonomy', [AdminCharacterTaxonomyController::class, 'update']);
            Route::post('characters/{character}/classify-taxonomy', [AdminCharacterTaxonomyController::class, 'classify']);
            Route::post('characters/{character}/generate-play-guide', [AdminCharacterPlayGuideController::class, 'generate']);
            Route::apiResource('admin-tasks', AdminTaskController::class);
            Route::apiResource('users', AdminUserController::class)->only(['index', 'show', 'update', 'destroy']);
            Route::get('wallet-transactions', [AdminWalletTransactionController::class, 'index']);
            Route::post('wallet-transactions/{id}/reverse', [AdminWalletTransactionController::class, 'reverse']);
            Route::post('uploads/image', [AdminMediaUploadController::class, 'store']);
            Route::get('chats', [AdminChatController::class, 'index']);
            Route::get('chats/{id}', [AdminChatController::class, 'show'])->whereNumber('id');
            Route::delete('chats/{id}', [AdminChatController::class, 'destroy'])->whereNumber('id');

            // 对话调试器：仅超级管理员可读取每次模型调用实际使用的最终提示词与请求参数。
            Route::prefix('debugger')->middleware('super_admin')->group(function (): void {
                Route::get('model-calls', [ChatDebuggerController::class, 'index']);
                Route::get('model-calls/{id}', [ChatDebuggerController::class, 'show'])->whereNumber('id');
            });

            Route::post('notifications', [CommunityController::class, 'notify']);
            Route::get('audit-logs', [AdminAuditLogController::class, 'index']);
        });
    });

    // 注意：不提供无签名的 /payments/callback。所有支付结果必须由服务端向渠道/链上查证后入账。

    // 生成媒体文件（公开只读，UUID 文件名）
    Route::get('media/images/{file}', [GenerationController::class, 'imageFile']);
    Route::get('media/voices/{file}', [GenerationController::class, 'voiceFile']);
    Route::get('media/characters/{file}', [CharacterController::class, 'avatarFile']);
    Route::get('media/uploads/{scope}/{file}', [AdminMediaUploadController::class, 'show']);
});
