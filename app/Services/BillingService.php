<?php

namespace App\Services;

use App\Exceptions\BillingException;
use App\Models\AiBillingRecord;
use App\Models\AiModelPrice;
use App\Models\CoinLot;
use App\Models\User;
use App\Models\WalletAccount;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * AI 用量计费：后台最终收费价 → 预授权（冻结）→ 按真实用量结算。
 *
 * 口径：
 *  - US$1 = 10,000 点；1 点 = 1 钻石 = 1 金币的消费购买力；
 *  - 每次向上取整到 100 点，最低 100 点；
 *  - 先扣 30 天有效金币（最早到期批次优先 FEFO），不足再扣钻石；
 *  - 后台填写的就是用户最终收费单价，系统不再乘倍率。
 */
class BillingService
{
    public function __construct(protected WalletService $wallet) {}

    public function priceFor(string $model, string $modelType): AiModelPrice
    {
        $model = trim($model);
        $price = AiModelPrice::query()
            ->where('model_type', $modelType)
            ->where('model', $model)
            ->where('is_active', true)
            ->first();

        if (! $price) {
            $label = ['chat' => '对话', 'image' => '生图', 'tts' => '语音'][$modelType] ?? $modelType;
            $menu = ['chat' => '对话模型管理', 'image' => '生图模型管理', 'tts' => 'TTS模型管理'][$modelType] ?? '模型管理';
            throw new BillingException("模型「{$model}」尚未配置启用的{$label}计费价格，请联系管理员在后台「{$menu}」中填写后再试。", 503);
        }

        return $price;
    }

    public function pointsPerUsd(): int
    {
        return max(1, (int) config('billing.points_per_usd', 10000));
    }

    public function pointStep(): int
    {
        return max(1, (int) config('billing.point_step', 100));
    }

    public function roundPoints(float $rawPoints): int
    {
        if ($rawPoints <= 0.000000001) {
            return 0;
        }
        $step = $this->pointStep();
        // 容忍浮点误差，避免恰好 200 点因精度变成 300 点；真实超出仍严格执行向上取整。
        $steps = (int) ceil(($rawPoints / $step) - 1e-9);

        return max(1, $steps) * $step;
    }

    public function snapshotForPrice(AiModelPrice $price): array
    {
        $snapshot = [
            'model_type' => $price->model_type,
            'points_per_usd' => $this->pointsPerUsd(),
            'point_step' => $this->pointStep(),
        ];

        if ($price->model_type === 'chat') {
            if ($price->input_price === null || $price->output_price === null || (float) $price->input_price <= 0 || (float) $price->output_price <= 0) {
                throw new BillingException("模型「{$price->model}」未配置有效的输入/输出 token 收费价，请联系管理员在后台「对话模型管理」中补全。", 503);
            }
            $input = (float) $price->input_price;
            $snapshot += [
                'input_price_usd' => $input,
                'output_price_usd' => (float) $price->output_price,
                'cache_read_price_usd' => $price->cache_read_price !== null ? (float) $price->cache_read_price : $input,
                'cache_write_price_usd' => $price->cache_write_price !== null ? (float) $price->cache_write_price : $input,
            ];
        } else {
            if ($price->unit_price === null || (float) $price->unit_price <= 0) {
                $unit = $price->model_type === 'image' ? '每张图片' : '每 N 秒语音';
                $menu = $price->model_type === 'image' ? '生图模型管理' : 'TTS模型管理';
                throw new BillingException("模型「{$price->model}」未配置有效的{$unit}收费价，请联系管理员在后台「{$menu}」中补全。", 503);
            }
            $unitSeconds = $price->model_type === 'tts' ? max(1, (int) ($price->unit_seconds ?: 1)) : 1;
            $snapshot += [
                'unit_price_usd' => (float) $price->unit_price,
                'unit_seconds' => $unitSeconds,
                'unit_label' => $price->model_type === 'image' ? 'image' : 'second',
            ];
        }

        return $snapshot;
    }

    public function tokenQuote(
        float $inputPrice,
        float $cacheReadPrice,
        float $cacheWritePrice,
        float $outputPrice,
        int $inputTokens,
        int $outputTokens,
        int $cachedInput = 0,
        int $cacheWrite = 0,
    ): array {
        $inputTokens = max(0, $inputTokens);
        $outputTokens = max(0, $outputTokens);
        $cachedInput = max(0, min($cachedInput, $inputTokens));
        $cacheWrite = max(0, min($cacheWrite, max(0, $inputTokens - $cachedInput)));
        $uncached = max(0, $inputTokens - $cachedInput - $cacheWrite);

        $rawUsd = (
            $uncached * $inputPrice
            + $cachedInput * $cacheReadPrice
            + $cacheWrite * $cacheWritePrice
            + $outputTokens * $outputPrice
        ) / 1_000_000;
        $rawPoints = $rawUsd * $this->pointsPerUsd();

        return [
            'raw_usd' => round($rawUsd, 10),
            'raw_points' => round($rawPoints, 6),
            'rounded_points' => $this->roundPoints($rawPoints),
        ];
    }

    protected function tokenQuoteFromSnapshot(array $snapshot, int $inputTokens, int $outputTokens, int $cachedInput = 0, int $cacheWrite = 0): array
    {
        return $this->tokenQuote(
            (float) ($snapshot['input_price_usd'] ?? 0),
            (float) ($snapshot['cache_read_price_usd'] ?? ($snapshot['input_price_usd'] ?? 0)),
            (float) ($snapshot['cache_write_price_usd'] ?? ($snapshot['input_price_usd'] ?? 0)),
            (float) ($snapshot['output_price_usd'] ?? 0),
            $inputTokens,
            $outputTokens,
            $cachedInput,
            $cacheWrite,
        );
    }

    protected function mediaQuoteFromSnapshot(array $snapshot, string $modelType, float $quantity): array
    {
        $unitPrice = (float) ($snapshot['unit_price_usd'] ?? 0);
        if ($modelType === 'image') {
            $billableUnits = max(0.0, $quantity);
            $unitCount = $billableUnits;
            $unitLabel = 'image';
            $unitSeconds = 1;
        } else {
            // TTS 按秒计费：$quantity 为音频秒数，$unitPrice 为每 unit_seconds 秒的收费价
            $unitSeconds = max(1, (int) ($snapshot['unit_seconds'] ?? 1));
            $unitCount = max(0.0, $quantity);
            $billableUnits = $unitCount / $unitSeconds;
            $unitLabel = 'second';
        }
        $rawUsd = $billableUnits * $unitPrice;
        $rawPoints = $rawUsd * $this->pointsPerUsd();

        return [
            'raw_usd' => round($rawUsd, 10),
            'raw_points' => round($rawPoints, 6),
            'rounded_points' => $this->roundPoints($rawPoints),
            'unit_count' => round($unitCount, 6),
            'unit_label' => $snapshot['unit_label'] ?? $unitLabel,
            'unit_seconds' => $unitSeconds,
        ];
    }

    /**
     * TTS 预授权估算：按 1x 语速约 4 个汉字/秒保守估算（实际以 audio_length 毫秒结算）。
     */
    public function estimateSpeechSeconds(string $text, float $speed = 1.0): float
    {
        $chars = mb_strlen(trim($text));
        if ($chars <= 0) {
            return 1.0;
        }
        $speed = max(0.5, min(2.0, $speed > 0 ? $speed : 1.0));

        return round(max(1.0, $chars / (4.0 * $speed)), 3);
    }

    /**
     * 结算用 TTS 时长（秒）：优先取 MiniMax 返回的 duration_ms（audio_length 毫秒），缺失才回退估算。
     */
    public function speechSeconds(int|float|string|null $durationMs, string $text, float $speed = 1.0): float
    {
        if ($durationMs !== null && is_numeric($durationMs) && (float) $durationMs > 0) {
            return round((float) $durationMs / 1000, 3);
        }

        return $this->estimateSpeechSeconds($text, $speed);
    }

    /** 保守估算消息 token 数：按 UTF-8 字节数 / 2 + 每条消息开销，通常高于真实 BPE token 数。 */
    public function estimateTextTokens(string $text): int
    {
        if (trim($text) === '') {
            return 0;
        }

        return (int) ceil(strlen($text) / 2) + 1;
    }

    public function estimateMessagesTokens(array $messages): int
    {
        $total = 0;
        foreach ($messages as $message) {
            if (! is_array($message)) {
                continue;
            }
            $content = $message['content'] ?? '';
            if (is_array($content)) {
                $content = json_encode($content, JSON_UNESCAPED_UNICODE) ?: '';
            }
            $total += $this->estimateTextTokens((string) $content) + 12;
        }

        return max(1, $total);
    }

    public function normalizeUpstreamUsage(array $usage): array
    {
        $input = (int) ($usage['prompt_tokens'] ?? $usage['input_tokens'] ?? 0);
        $output = (int) ($usage['completion_tokens'] ?? $usage['output_tokens'] ?? 0);
        $details = is_array($usage['prompt_tokens_details'] ?? null) ? $usage['prompt_tokens_details'] : [];
        $completionDetails = is_array($usage['completion_tokens_details'] ?? null) ? $usage['completion_tokens_details'] : [];
        $cached = (int) (
            $details['cached_tokens']
            ?? $usage['cache_read_input_tokens']
            ?? $usage['cached_tokens']
            ?? $usage['prompt_cache_hit_tokens']
            ?? 0
        );
        $cacheWrite = (int) ($details['cache_write_tokens'] ?? $usage['cache_creation_input_tokens'] ?? 0);
        $reasoning = (int) ($completionDetails['reasoning_tokens'] ?? $usage['reasoning_tokens'] ?? 0);
        $cached = max(0, min($cached, $input));
        $cacheWrite = max(0, min($cacheWrite, max(0, $input - $cached)));

        return [
            'input_tokens' => max(0, $input),
            'cached_input_tokens' => $cached,
            'cache_write_tokens' => $cacheWrite,
            'output_tokens' => max(0, $output),
            'reasoning_tokens' => max(0, $reasoning),
        ];
    }

    public function holdTokenUsage(
        User $user,
        string $model,
        string $modelType,
        array $messages,
        int $maxOutputTokens,
        string $requestKey,
        string $purpose,
        array $context = [],
    ): AiBillingRecord {
        $this->releaseStaleHoldsForUser($user);
        $price = $this->priceFor($model, $modelType);
        if ($price->model_type !== 'chat') {
            throw new BillingException('计费类型不匹配', 500);
        }
        $snapshot = $this->snapshotForPrice($price);
        $inputEstimate = $this->estimateMessagesTokens($messages);
        $maxOutputTokens = max(1, $maxOutputTokens);
        $quote = $this->tokenQuote(
            (float) $snapshot['input_price_usd'],
            (float) $snapshot['cache_read_price_usd'],
            (float) $snapshot['cache_write_price_usd'],
            (float) $snapshot['output_price_usd'],
            $inputEstimate,
            $maxOutputTokens,
        );
        // 超时兜底按「输入 token + 500 积分」计费，预授权至少覆盖该金额。
        $inputOnlyQuote = $this->tokenQuote(
            (float) $snapshot['input_price_usd'],
            (float) $snapshot['cache_read_price_usd'],
            (float) $snapshot['cache_write_price_usd'],
            (float) $snapshot['output_price_usd'],
            $inputEstimate,
            0,
        );
        $timeoutFloor = $this->roundPoints($inputOnlyQuote['raw_points'] + $this->timeoutPenaltyPoints());
        $holdPoints = max($this->pointStep(), $quote['rounded_points'], $timeoutFloor);

        return $this->createHold($user, $price, $holdPoints, $purpose, $requestKey, $context, $snapshot, [
            'usage_source' => 'estimated',
            'input_tokens' => $inputEstimate,
        ]);
    }

    public function holdMediaUsage(
        User $user,
        string $model,
        string $modelType,
        float|int $quantity,
        string $requestKey,
        string $purpose,
        array $context = [],
    ): AiBillingRecord {
        $this->releaseStaleHoldsForUser($user);
        $price = $this->priceFor($model, $modelType);
        if (! in_array($price->model_type, ['image', 'tts'], true)) {
            throw new BillingException('计费类型不匹配', 500);
        }
        $snapshot = $this->snapshotForPrice($price);
        $quote = $this->mediaQuoteFromSnapshot($snapshot, $price->model_type, (float) $quantity);
        $holdPoints = max($this->pointStep(), $quote['rounded_points']);

        return $this->createHold($user, $price, $holdPoints, $purpose, $requestKey, $context, $snapshot, [
            'unit_count' => $quote['unit_count'],
            'unit_label' => $quote['unit_label'],
        ]);
    }

    protected function createHold(
        User $user,
        AiModelPrice $price,
        int $points,
        string $purpose,
        string $requestKey,
        array $context,
        array $snapshot,
        array $initialFields = [],
    ): AiBillingRecord {
        return DB::transaction(function () use ($user, $price, $points, $purpose, $requestKey, $context, $snapshot, $initialFields): AiBillingRecord {
            $existing = AiBillingRecord::where('request_key', $requestKey)->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }

            $wallet = $this->wallet->lockWallet($user);
            $this->wallet->expireCoinsLocked($user, $wallet);

            $need = $points;
            $allocations = [];
            $coinHold = 0;
            $step = $this->pointStep();

            $lots = CoinLot::query()
                ->where('user_id', $user->id)
                ->where('status', 'active')
                ->where('expires_at', '>', now())
                ->whereColumn('remaining_amount', '>', 'locked_amount')
                ->orderBy('expires_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($lots as $lot) {
                if ($need <= 0) {
                    break;
                }
                $available = (int) $lot->remaining_amount - (int) $lot->locked_amount;
                $available = (int) (floor($available / $step) * $step);
                if ($available <= 0) {
                    continue;
                }
                $take = min($need, $available);
                $lot->locked_amount = (int) $lot->locked_amount + $take;
                $lot->save();
                $allocations[] = ['lot_id' => $lot->id, 'amount' => $take];
                $coinHold += $take;
                $need -= $take;
            }

            $diamondAvailable = (int) $wallet->diamonds - (int) $wallet->locked_diamonds;
            $diamondAvailable = (int) (floor(max(0, $diamondAvailable) / $step) * $step);
            if ($need > 0 && $diamondAvailable < $need) {
                $availableTotal = $coinHold + $diamondAvailable;
                throw new BillingException(
                    "可用余额不足：本次需预授权 {$points} 点，当前可用 {$availableTotal} 点（金币优先，不足再扣钻石）。请充值钻石或完成任务领取金币后再试。",
                    402,
                );
            }
            $diamondHold = $need;

            if ($coinHold > 0) {
                $wallet->locked_coins = (int) $wallet->locked_coins + $coinHold;
            }
            if ($diamondHold > 0) {
                $wallet->locked_diamonds = (int) $wallet->locked_diamonds + $diamondHold;
            }
            $wallet->save();

            return AiBillingRecord::create(array_merge([
                'user_id' => $user->id,
                'tenant_id' => $user->tenant_id ? (int) $user->tenant_id : null,
                'purpose' => $purpose,
                'provider' => $context['provider'] ?? $price->provider,
                'model' => $price->model,
                'model_type' => $price->model_type,
                'api_connection_id' => $context['api_connection_id'] ?? null,
                'chat_session_id' => $context['chat_session_id'] ?? null,
                'chat_message_id' => $context['chat_message_id'] ?? null,
                'message_creation_id' => $context['message_creation_id'] ?? null,
                'image_generation_id' => $context['image_generation_id'] ?? null,
                'voice_generation_id' => $context['voice_generation_id'] ?? null,
                'request_key' => $requestKey,
                'status' => 'held',
                'pricing_snapshot' => $snapshot,
                'held_coins' => $coinHold,
                'held_diamonds' => $diamondHold,
                'hold_allocations' => $allocations,
                'held_at' => now(),
                'hold_expires_at' => now()->addMinutes(max(1, (int) config('billing.hold_ttl_minutes', 10))),
            ], $initialFields));
        });
    }

    public function settleToken(int $recordId, array $usage): AiBillingRecord
    {
        return DB::transaction(function () use ($recordId, $usage): AiBillingRecord {
            $record = AiBillingRecord::whereKey($recordId)->lockForUpdate()->firstOrFail();
            if ($record->status !== 'held') {
                return $record;
            }
            $snapshot = is_array($record->pricing_snapshot) ? $record->pricing_snapshot : [];
            $inputTokens = max(0, (int) ($usage['input_tokens'] ?? 0));
            $outputTokens = max(0, (int) ($usage['output_tokens'] ?? 0));
            $cachedInput = max(0, (int) ($usage['cached_input_tokens'] ?? 0));
            $cacheWrite = max(0, (int) ($usage['cache_write_tokens'] ?? 0));
            $reasoning = max(0, (int) ($usage['reasoning_tokens'] ?? 0));
            $quote = $this->tokenQuoteFromSnapshot($snapshot, $inputTokens, $outputTokens, $cachedInput, $cacheWrite);

            return $this->applySettlement($record, $quote['rounded_points'], [
                'usage_source' => $usage['usage_source'] ?? 'upstream',
                'input_tokens' => $inputTokens,
                'cached_input_tokens' => $cachedInput,
                'cache_write_tokens' => $cacheWrite,
                'output_tokens' => $outputTokens,
                'reasoning_tokens' => $reasoning,
                'total_tokens' => $inputTokens + $outputTokens,
                'raw_points' => $quote['raw_points'],
                'error' => null,
            ]);
        });
    }

    public function settleMedia(int $recordId, float|int $quantity): AiBillingRecord
    {
        return DB::transaction(function () use ($recordId, $quantity): AiBillingRecord {
            $record = AiBillingRecord::whereKey($recordId)->lockForUpdate()->firstOrFail();
            if ($record->status !== 'held') {
                return $record;
            }
            $snapshot = is_array($record->pricing_snapshot) ? $record->pricing_snapshot : [];
            $quote = $this->mediaQuoteFromSnapshot($snapshot, (string) $record->model_type, (float) $quantity);

            return $this->applySettlement($record, $quote['rounded_points'], [
                'usage_source' => 'actual',
                'unit_count' => $quote['unit_count'],
                'unit_label' => $quote['unit_label'],
                'raw_points' => $quote['raw_points'],
                'error' => null,
            ]);
        });
    }

    public function timeoutPenaltyPoints(): int
    {
        return max(0, (int) config('billing.timeout_penalty_points', 500));
    }

    /**
     * 对话模型请求超时中断结算：只收「输入 token 费用 + 固定 500 积分」，已生成的部分输出不计费。
     * 输入 token 优先使用上游已返回的 input_tokens，否则由控制器传入保守估算值。
     */
    public function settleTimeout(int $recordId, array $usage, string $error): AiBillingRecord
    {
        return DB::transaction(function () use ($recordId, $usage, $error): AiBillingRecord {
            $record = AiBillingRecord::whereKey($recordId)->lockForUpdate()->firstOrFail();
            if ($record->status !== 'held') {
                return $record;
            }
            $snapshot = is_array($record->pricing_snapshot) ? $record->pricing_snapshot : [];
            $inputTokens = max(0, (int) ($usage['input_tokens'] ?? 0));
            $cachedInput = max(0, (int) ($usage['cached_input_tokens'] ?? 0));
            $cacheWrite = max(0, (int) ($usage['cache_write_tokens'] ?? 0));
            $outputTokens = max(0, (int) ($usage['output_tokens'] ?? 0));
            $reasoningTokens = max(0, (int) ($usage['reasoning_tokens'] ?? 0));

            $inputQuote = $this->tokenQuoteFromSnapshot($snapshot, $inputTokens, 0, $cachedInput, $cacheWrite);
            $rawPoints = $inputQuote['raw_points'] + $this->timeoutPenaltyPoints();
            $roundedPoints = max($this->pointStep(), $this->roundPoints($rawPoints));

            return $this->applySettlement($record, $roundedPoints, [
                'usage_source' => 'timeout',
                'input_tokens' => $inputTokens,
                'cached_input_tokens' => $cachedInput,
                'cache_write_tokens' => $cacheWrite,
                'output_tokens' => $outputTokens,
                'reasoning_tokens' => $reasoningTokens,
                'total_tokens' => $inputTokens + $outputTokens,
                'raw_points' => round($rawPoints, 6),
                'error' => mb_substr($error, 0, 1000),
            ]);
        });
    }

    protected function applySettlement(AiBillingRecord $record, int $points, array $fields): AiBillingRecord
    {
        $user = User::findOrFail($record->user_id);
        $wallet = $this->wallet->lockWallet($user);
        $this->wallet->expireCoinsLocked($user, $wallet);

        $heldCoins = (int) $record->held_coins;
        $heldDiamonds = (int) $record->held_diamonds;
        $allocations = is_array($record->hold_allocations) ? $record->hold_allocations : [];
        $coinsNeeded = min($heldCoins, $points);
        $remainingCoins = $coinsNeeded;
        $coinsConsumed = 0;

        foreach ($allocations as $entry) {
            $lot = CoinLot::whereKey((int) ($entry['lot_id'] ?? 0))->lockForUpdate()->first();
            if (! $lot) {
                continue;
            }
            $amount = max(0, (int) ($entry['amount'] ?? 0));
            $consume = min($amount, $remainingCoins);
            $lot->locked_amount = max(0, (int) $lot->locked_amount - $amount);
            $lot->remaining_amount = max(0, (int) $lot->remaining_amount - $consume);
            if ((int) $lot->remaining_amount <= 0) {
                $lot->status = 'depleted';
            } elseif ($lot->expires_at && $lot->expires_at->lte(now()) && (int) $lot->remaining_amount <= (int) $lot->locked_amount) {
                $lot->status = 'expired';
            }
            $lot->save();
            $coinsConsumed += $consume;
            $remainingCoins -= $consume;
        }

        $diamondsConsumed = min($heldDiamonds, max(0, $points - $coinsConsumed));
        $wallet->locked_coins = max(0, (int) $wallet->locked_coins - $heldCoins);
        $wallet->locked_diamonds = max(0, (int) $wallet->locked_diamonds - $heldDiamonds);

        // 实际用量超过预授权（保守估算下罕见）：再从当前可用余额补扣，仍不足则记录 uncovered_points。
        $extraNeeded = max(0, $points - $coinsConsumed - $diamondsConsumed);
        $extraCoins = 0;
        $extraDiamonds = 0;
        $uncovered = 0;
        $step = $this->pointStep();
        if ($extraNeeded > 0) {
            $left = $extraNeeded;
            $lots = CoinLot::query()
                ->where('user_id', $user->id)
                ->where('status', 'active')
                ->where('expires_at', '>', now())
                ->whereColumn('remaining_amount', '>', 'locked_amount')
                ->orderBy('expires_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            foreach ($lots as $lot) {
                if ($left <= 0) {
                    break;
                }
                $available = (int) $lot->remaining_amount - (int) $lot->locked_amount;
                $available = (int) (floor($available / $step) * $step);
                if ($available <= 0) {
                    continue;
                }
                $take = min($left, $available);
                $lot->remaining_amount = (int) $lot->remaining_amount - $take;
                if ((int) $lot->remaining_amount <= 0) {
                    $lot->status = 'depleted';
                }
                $lot->save();
                $extraCoins += $take;
                $left -= $take;
            }
            if ($left > 0) {
                $diamondAvailable = max(0, (int) $wallet->diamonds - (int) $wallet->locked_diamonds);
                $diamondAvailable = (int) (floor($diamondAvailable / $step) * $step);
                $takeDiamonds = min($left, $diamondAvailable);
                $extraDiamonds += $takeDiamonds;
                $left -= $takeDiamonds;
            }
            $uncovered = $left;
        }

        $totalCoinsCharged = $coinsConsumed + $extraCoins;
        $totalDiamondsCharged = $diamondsConsumed + $extraDiamonds;

        $wallet->coins = max(0, (int) $wallet->coins - $totalCoinsCharged);
        $wallet->diamonds = max(0, (int) $wallet->diamonds - $totalDiamondsCharged);
        $wallet->save();
        $this->wallet->syncUser($user, $wallet);

        $description = 'AI 计费 · '.$record->purpose.' · '.$record->model.' · '.$points.' 点';
        if ($totalCoinsCharged > 0) {
            $this->wallet->appendLedger(
                $user,
                $wallet,
                'coins',
                'debit',
                -$totalCoinsCharged,
                'consume',
                'ai_billing',
                $record->id,
                $description.'（金币优先）',
                'ai_billing:'.$record->id.':coins',
            );
        }
        if ($totalDiamondsCharged > 0) {
            $this->wallet->appendLedger(
                $user,
                $wallet,
                'diamonds',
                'debit',
                -$totalDiamondsCharged,
                'consume',
                'ai_billing',
                $record->id,
                $description,
                'ai_billing:'.$record->id.':diamonds',
            );
        }

        $record->fill(array_merge($fields, [
            'status' => 'settled',
            'rounded_points' => $points,
            'charged_coins' => $totalCoinsCharged,
            'charged_diamonds' => $totalDiamondsCharged,
            'uncovered_points' => $uncovered,
            'revenue_usd' => round($points / $this->pointsPerUsd(), 6),
            'settled_at' => now(),
        ]))->save();

        // 预授权释放后如果有正好过期的金币余量，立刻核销，避免过期金币可再次被扣。
        $this->wallet->expireCoinsLocked($user, $wallet);

        return $record->fresh();
    }

    public function release(int $recordId, ?string $error = null, string $status = 'released'): AiBillingRecord
    {
        return DB::transaction(function () use ($recordId, $error, $status): AiBillingRecord {
            $record = AiBillingRecord::whereKey($recordId)->lockForUpdate()->firstOrFail();
            if ($record->status !== 'held') {
                return $record;
            }
            $user = User::findOrFail($record->user_id);
            $wallet = $this->wallet->lockWallet($user);
            $this->wallet->expireCoinsLocked($user, $wallet);

            $allocations = is_array($record->hold_allocations) ? $record->hold_allocations : [];
            foreach ($allocations as $entry) {
                $lot = CoinLot::whereKey((int) ($entry['lot_id'] ?? 0))->lockForUpdate()->first();
                if (! $lot) {
                    continue;
                }
                $amount = max(0, (int) ($entry['amount'] ?? 0));
                $lot->locked_amount = max(0, (int) $lot->locked_amount - $amount);
                $lot->save();
            }
            $wallet->locked_coins = max(0, (int) $wallet->locked_coins - (int) $record->held_coins);
            $wallet->locked_diamonds = max(0, (int) $wallet->locked_diamonds - (int) $record->held_diamonds);
            $wallet->save();

            $record->update([
                'status' => $status,
                'error' => $error ? mb_substr($error, 0, 1000) : null,
                'released_at' => now(),
            ]);

            $this->wallet->expireCoinsLocked($user, $wallet);

            return $record->fresh();
        });
    }

    public function releaseStaleHoldsForUser(User $user): int
    {
        $ids = AiBillingRecord::query()
            ->where('user_id', $user->id)
            ->where('status', 'held')
            ->where('hold_expires_at', '<', now())
            ->limit(100)
            ->pluck('id');

        foreach ($ids as $id) {
            try {
                $this->release((int) $id, '预授权超时自动释放', 'released');
            } catch (Throwable $e) {
                // 单个异常不应阻塞用户下一次调用；定时维护命令会再次清理。
            }
        }

        return $ids->count();
    }

    public function releaseStaleHolds(): int
    {
        $ids = AiBillingRecord::query()
            ->where('status', 'held')
            ->where('hold_expires_at', '<', now())
            ->limit(500)
            ->pluck('id');
        foreach ($ids as $id) {
            try {
                $this->release((int) $id, '预授权超时自动释放', 'released');
            } catch (Throwable $e) {
                // 忽略单个失败，下一次维护重试
            }
        }

        return $ids->count();
    }

    public function expireAllCoins(): int
    {
        $userIds = CoinLot::query()
            ->where('expires_at', '<=', now())
            ->where('remaining_amount', '>', 0)
            ->distinct()
            ->pluck('user_id');
        $count = 0;
        foreach ($userIds as $userId) {
            $user = User::find((int) $userId);
            if (! $user) {
                continue;
            }
            try {
                $this->wallet->expireCoinsForUser($user);
                $count++;
            } catch (Throwable $e) {
                // 忽略单个用户异常
            }
        }

        return $count;
    }
}
