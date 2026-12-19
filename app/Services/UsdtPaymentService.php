<?php

namespace App\Services;

use App\Models\Order;
use App\Models\PaymentChannel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * USDT (TRC-20) 收款与链上校验。
 *
 * 渠道 config（加密保存在 payment_channels.config_encrypted）字段：
 *   wallet_address  必填，TRON 收款地址（T 开头 Base58Check）
 *   contract        可选，USDT 合约地址，默认主网 TRC-20 USDT
 *   rate            可选，1 USDT 折合多少 USD，默认 1
 *   confirmations   可选，要求的最小区块确认数，默认 19（可调低用于小额快速到账）
 *   api_base        可选，TronGrid API 根地址，默认 https://api.trongrid.io
 *   api_key         可选，TronGrid API Key（不配置也可用公共限速接口）
 *   network         可选，展示用网络名，默认 TRC20
 *
 * 链上查证走两个数据源，任一可用即可（公共 TronGrid 有限速，429/5xx 时自动降级）：
 *   1. TronGrid  GET {api_base}/v1/transactions/{txid}/events?event_name=Transfer
 *   2. Tronscan  GET {tronscan_base}/api/transaction-info?hash={txid}
 * 校验内容：
 *   1. 交易包含调用 USDT 合约的 Transfer 事件；
 *   2. 收款地址与渠道钱包地址一致；
 *   3. 转入金额 ≥ 订单应付 USDT 数量（6 位精度整数）；
 *   4. 最新区块确认数 ≥ confirmations。
 * 余额最终按实际到账金额判断（多付按应付结算，不找零）。
 */
class UsdtPaymentService
{
    public const DRIVER = 'usdt_trc20';

    public const DEFAULT_CONTRACT = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';

    /** 已确认交易的转账明细不可变，缓存 60s 以降低公共节点限速压力 */
    private const TRANSFER_CACHE_TTL = 60;

    /** 最新区块高度缓存 3s（TRON 出块间隔 3s） */
    private const BLOCK_CACHE_TTL = 3;

    /** @return array<string, mixed> */
    public function configFor(PaymentChannel $channel): array
    {
        $raw = $channel->config_encrypted;
        $config = is_array($raw) ? $raw : [];
        $address = trim((string) ($config['wallet_address'] ?? ''));
        if ($address === '') {
            throw new RuntimeException('USDT 收款渠道尚未配置收款地址');
        }

        $rate = isset($config['rate']) && is_numeric($config['rate']) ? (float) $config['rate'] : 1.0;
        if ($rate <= 0) {
            throw new RuntimeException('USDT 渠道汇率配置无效');
        }

        return [
            'wallet_address' => $address,
            'contract' => trim((string) ($config['contract'] ?? '')) ?: self::DEFAULT_CONTRACT,
            'rate' => $rate,
            'confirmations' => max(1, min(100, (int) ($config['confirmations'] ?? 19))),
            'api_base' => rtrim((string) ($config['api_base'] ?? config('services.trongrid.base_url', 'https://api.trongrid.io')), '/'),
            'api_key' => trim((string) ($config['api_key'] ?? config('services.trongrid.api_key', ''))),
            'tronscan_base' => rtrim((string) config('services.tronscan.base_url', 'https://apilist.tronscanapi.com'), '/'),
            'network' => trim((string) ($config['network'] ?? 'TRC20')) ?: 'TRC20',
        ];
    }

    /** 以 USD 标价换算应付 USDT，向上取整到 0.01 USDT，避免少收 */
    public function quote(PaymentChannel $channel, float $priceUsd): array
    {
        $config = $this->configFor($channel);
        if ($priceUsd <= 0) {
            throw new RuntimeException('订单金额无效');
        }
        $amount = ceil(($priceUsd / $config['rate']) * 100) / 100;
        $amount = max(0.01, $amount);

        return [
            'currency' => 'USDT',
            'network' => $config['network'],
            'rate' => $config['rate'],
            'amount' => number_format($amount, 2, '.', ''),
            'units' => (int) round($amount * 1_000_000),
            'address' => $config['wallet_address'],
            'contract' => $config['contract'],
            'confirmations' => $config['confirmations'],
        ];
    }

    /** 规范化用户提交的 TxID：允许带 0x 前缀与大小写混排 */
    public function normalizeTxid(string $raw): string
    {
        $txid = strtolower(trim($raw));
        $txid = (string) preg_replace('/^0x/', '', $txid);
        if (! preg_match('/^[0-9a-f]{64}$/', $txid)) {
            throw new RuntimeException('交易哈希格式不正确（应为 64 位十六进制 TRON 交易哈希，可带 0x 前缀）');
        }

        return $txid;
    }

    /**
     * 查询并校验一笔 USDT 转账。
     *
     * @return array{state:string,confirmations:int,required_confirmations:int,txid:string,paid_units:int,paid_amount:string,block_number:int,raw:array<string,mixed>}
     */
    public function verify(Order $order, PaymentChannel $channel, string $txid): array
    {
        $txid = $this->normalizeTxid($txid);
        $config = $this->configFor($channel);
        $meta = is_array($order->meta) ? $order->meta : [];
        $requiredUnits = (int) ($meta['pay_units'] ?? 0);
        if ($requiredUnits <= 0) {
            throw new RuntimeException('订单缺少应付金额信息，请重新下单');
        }

        $recipientHex = $this->addressToHex($config['wallet_address']);
        $chain = $this->fetchTransfers($txid, $config);

        $paidUnits = 0;
        $blockNumber = 0;
        $blockTimestamp = null;
        foreach ($chain['transfers'] as $transfer) {
            if (! $this->matchesRecipient($transfer, $config, $recipientHex)) {
                continue;
            }
            $units = (int) ($transfer['units'] ?? 0);
            if ($units <= 0) {
                continue;
            }
            $paidUnits += $units;
            $blockNumber = max($blockNumber, (int) ($transfer['block_number'] ?? 0));
            $blockTimestamp = $transfer['timestamp'] ?? $blockTimestamp;
        }

        if ($paidUnits <= 0) {
            if ($chain['failed']) {
                throw new RuntimeException('该交易执行失败（未成功转账），请确认交易状态后重试');
            }
            throw new RuntimeException($chain['found']
                ? '该交易中没有向本渠道收款地址转入 USDT 的记录，请核对交易哈希'
                : '未找到该交易，或交易尚未上链；请确认交易哈希后重试');
        }
        if ($paidUnits < $requiredUnits) {
            throw new RuntimeException(sprintf(
                '转账金额不足：订单应付 %.2f USDT，实际转入 %.2f USDT',
                $requiredUnits / 1_000_000,
                $paidUnits / 1_000_000,
            ));
        }

        $confirmations = $this->resolveConfirmations($txid, $config, $blockNumber);
        $state = $confirmations >= $config['confirmations'] ? 'paid' : 'pending';

        return [
            'state' => $state,
            'confirmations' => $confirmations,
            'required_confirmations' => $config['confirmations'],
            'txid' => $txid,
            'paid_units' => $paidUnits,
            'paid_amount' => number_format($paidUnits / 1_000_000, 6, '.', ''),
            'block_number' => $blockNumber,
            'block_timestamp' => $blockTimestamp,
            'raw' => [
                'txid' => $txid,
                'paid_units' => $paidUnits,
                'block_number' => $blockNumber,
                'confirmations' => $confirmations,
                'network' => $config['network'],
                'contract' => $config['contract'],
                'source' => $chain['source'],
            ],
        ];
    }

    /**
     * 依次尝试 TronGrid → Tronscan，返回归一化的 USDT 合约转账明细。
     *
     * @return array{transfers:array<int,array<string,mixed>>,found:bool,failed:bool,source:?string}
     */
    protected function fetchTransfers(string $txid, array $config): array
    {
        $cacheKey = 'usdt:chain:'.$txid.':'.strtolower($config['wallet_address']).':'.strtolower($config['contract']);
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && ! empty($cached['transfers'])) {
            return $cached;
        }

        $found = false;
        $failed = false;
        foreach (['trongrid', 'tronscan'] as $provider) {
            try {
                $result = $provider === 'trongrid'
                    ? $this->fetchFromTronGrid($txid, $config)
                    : $this->fetchFromTronscan($txid, $config);
            } catch (\Throwable $e) {
                // 单个数据源不可用（限速 / 5xx / 网络）时降级到下一个数据源
                continue;
            }
            $found = $found || $result['found'];
            $failed = $failed || $result['failed'];
            if ($result['transfers'] !== []) {
                Cache::put($cacheKey, $result, self::TRANSFER_CACHE_TTL);

                return $result;
            }
        }

        return ['transfers' => [], 'found' => $found, 'failed' => $failed, 'source' => null];
    }

    /** @return array{transfers:array<int,array<string,mixed>>,found:bool,failed:bool,source:string} */
    protected function fetchFromTronGrid(string $txid, array $config): array
    {
        $request = Http::acceptJson()->timeout(25);
        if ($config['api_key'] !== '') {
            $request = $request->withHeaders(['TRON-PRO-API-KEY' => $config['api_key']]);
        }
        $response = $request->get($config['api_base'].'/v1/transactions/'.$txid.'/events', [
            'event_name' => 'Transfer',
            'limit' => 200,
        ]);
        if (! $response->successful()) {
            if ($response->status() === 404) {
                return ['transfers' => [], 'found' => false, 'failed' => false, 'source' => 'trongrid'];
            }
            throw new RuntimeException('TronGrid HTTP '.$response->status());
        }
        $events = $response->json('data');
        if (! is_array($events) || $events === []) {
            return ['transfers' => [], 'found' => false, 'failed' => false, 'source' => 'trongrid'];
        }

        $transfers = [];
        foreach ($events as $event) {
            if (! is_array($event) || ($event['event_name'] ?? '') !== 'Transfer') {
                continue;
            }
            if (strcasecmp((string) ($event['contract_address'] ?? ''), $config['contract']) !== 0) {
                continue;
            }
            $result = is_array($event['result'] ?? null) ? $event['result'] : [];
            $units = $this->toUnits($result['value'] ?? ($result['2'] ?? null), 6);
            if ($units <= 0) {
                continue;
            }
            $transfers[] = [
                'to_hex' => (string) ($result['to'] ?? ''),
                'to_base58' => null,
                'units' => $units,
                'block_number' => (int) ($event['block_number'] ?? 0),
                'timestamp' => $event['block_timestamp'] ?? null,
            ];
        }

        return ['transfers' => $transfers, 'found' => true, 'failed' => false, 'source' => 'trongrid'];
    }

    /** @return array{transfers:array<int,array<string,mixed>>,found:bool,failed:bool,source:string} */
    protected function fetchFromTronscan(string $txid, array $config): array
    {
        $response = Http::acceptJson()->timeout(25)
            ->get($config['tronscan_base'].'/api/transaction-info', ['hash' => $txid]);
        if (! $response->successful()) {
            throw new RuntimeException('Tronscan HTTP '.$response->status());
        }
        $json = $response->json();
        if (! is_array($json) || empty($json['hash'])) {
            return ['transfers' => [], 'found' => false, 'failed' => false, 'source' => 'tronscan'];
        }
        $failed = isset($json['contractRet']) && strtoupper((string) $json['contractRet']) !== 'SUCCESS';

        $transfers = [];
        foreach ((array) ($json['trc20TransferInfo'] ?? []) as $item) {
            if (! is_array($item) || ($item['type'] ?? 'Transfer') !== 'Transfer') {
                continue;
            }
            if (strcasecmp((string) ($item['contract_address'] ?? ''), $config['contract']) !== 0) {
                continue;
            }
            $units = $this->toUnits($item['amount_str'] ?? null, (int) ($item['decimals'] ?? 6));
            if ($units <= 0) {
                continue;
            }
            $transfers[] = [
                'to_hex' => null,
                'to_base58' => (string) ($item['to_address'] ?? ''),
                'units' => $units,
                'block_number' => (int) ($json['block'] ?? 0),
                'timestamp' => $json['timestamp'] ?? null,
            ];
        }

        return ['transfers' => $transfers, 'found' => true, 'failed' => $failed, 'source' => 'tronscan'];
    }

    protected function matchesRecipient(array $transfer, array $config, string $recipientHex): bool
    {
        $base58 = $transfer['to_base58'] ?? null;
        if (is_string($base58) && $base58 !== '') {
            if ($base58 === $config['wallet_address']) {
                return true;
            }
            try {
                return $this->addressToHex($base58) === $recipientHex;
            } catch (\Throwable $e) {
                return false;
            }
        }
        $hex = $transfer['to_hex'] ?? null;
        if (is_string($hex) && $hex !== '') {
            return $this->normalizeHexAddress($hex) === $recipientHex;
        }

        return false;
    }

    /** 链上原始金额（字符串 / 十六进制）→ 6 位精度的 USDT 整数单位 */
    protected function toUnits($value, int $decimals = 6): int
    {
        if ($value === null || $value === '' || is_array($value)) {
            return 0;
        }
        if (is_string($value)) {
            $raw = trim($value);
            if ($raw === '') {
                return 0;
            }
            if (str_starts_with(strtolower($raw), '0x')) {
                $hex = ltrim(substr($raw, 2), '0');
                if ($hex === '' || ! ctype_xdigit($hex)) {
                    return 0;
                }
                if (strlen($hex) > 15) {
                    return PHP_INT_MAX; // 真实链上数据，远超应付金额时按上限处理
                }

                return (int) hexdec($hex);
            }
            if (! is_numeric($raw)) {
                return 0;
            }
            $value = $raw;
        }
        if (! is_numeric($value)) {
            return 0;
        }

        $scale = 6 - $decimals;
        if ($scale === 0) {
            return (int) $value;
        }
        if (function_exists('bcmul') && function_exists('bcpow')) {
            $factor = bcpow('10', (string) abs($scale), 0);

            return $scale > 0
                ? (int) bcmul((string) $value, $factor, 0)
                : (int) bcdiv((string) $value, $factor, 0);
        }

        return $scale > 0
            ? (int) round(((float) $value) * (10 ** $scale))
            : (int) round(((float) $value) / (10 ** (-$scale)));
    }

    protected function resolveConfirmations(string $txid, array $config, int $blockNumber): int
    {
        $latest = $this->latestBlockNumber($config);
        if ($latest > 0 && $blockNumber > 0) {
            return max(0, $latest - $blockNumber + 1);
        }
        $confirmations = $this->tronscanConfirmations($txid, $config);
        if ($confirmations !== null) {
            return max(0, $confirmations);
        }

        throw new RuntimeException('无法获取 TRON 最新区块高度，请稍后重试');
    }

    protected function latestBlockNumber(array $config): int
    {
        $cacheKey = 'usdt:nowblock:'.md5($config['api_base']);
        $cached = Cache::get($cacheKey);
        if (is_numeric($cached) && (int) $cached > 0) {
            return (int) $cached;
        }
        try {
            $request = Http::acceptJson()->timeout(15);
            if ($config['api_key'] !== '') {
                $request = $request->withHeaders(['TRON-PRO-API-KEY' => $config['api_key']]);
            }
            $response = $request->withBody('{}', 'application/json')
                ->send('POST', $config['api_base'].'/wallet/getnowblock');
            if ($response->successful()) {
                $number = (int) $response->json('block_header.raw_data.number', 0);
                if ($number > 0) {
                    Cache::put($cacheKey, $number, self::BLOCK_CACHE_TTL);

                    return $number;
                }
            }
        } catch (\Throwable $e) {
            return 0;
        }

        return 0;
    }

    protected function tronscanConfirmations(string $txid, array $config): ?int
    {
        try {
            $response = Http::acceptJson()->timeout(20)
                ->get($config['tronscan_base'].'/api/transaction-info', ['hash' => $txid]);
            if (! $response->successful()) {
                return null;
            }
            $value = $response->json('confirmations');

            return is_numeric($value) ? (int) $value : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** TRON Base58Check 地址 → 20 字节地址 hex（0x + 40 hex） */
    public function addressToHex(string $address): string
    {
        $alphabet = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
        $bytes = [];
        $length = strlen($address);
        for ($i = 0; $i < $length; $i++) {
            $carry = strpos($alphabet, $address[$i]);
            if ($carry === false) {
                throw new RuntimeException('USDT 收款地址格式不正确');
            }
            for ($j = count($bytes) - 1; $j >= 0; $j--) {
                $carry += $bytes[$j] * 58;
                $bytes[$j] = $carry & 0xff;
                $carry >>= 8;
            }
            while ($carry > 0) {
                array_unshift($bytes, $carry & 0xff);
                $carry >>= 8;
            }
        }
        for ($i = 0; $i < $length && $address[$i] === '1'; $i++) {
            array_unshift($bytes, 0);
        }
        if (count($bytes) !== 25) {
            throw new RuntimeException('USDT 收款地址格式不正确');
        }
        $binary = pack('C*', ...$bytes);
        $payload = substr($binary, 0, 21);
        $checksum = substr($binary, 21);
        $hash = hash('sha256', hash('sha256', $payload, true), true);
        if (substr($hash, 0, 4) !== $checksum || ord($payload[0]) !== 0x41) {
            throw new RuntimeException('USDT 收款地址校验失败');
        }

        return '0x'.bin2hex(substr($payload, 1));
    }

    protected function normalizeHexAddress(string $value): ?string
    {
        $raw = strtolower(preg_replace('/^0x/i', '', trim($value)));
        if ($raw === '' || ! ctype_xdigit($raw)) {
            return null;
        }
        if (strlen($raw) > 40) {
            $raw = substr($raw, -40);
        }

        return '0x'.str_pad($raw, 40, '0', STR_PAD_LEFT);
    }
}
