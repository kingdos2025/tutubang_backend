<?php

namespace App\Services;

use App\Models\Order;
use App\Models\PaymentChannel;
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
 * 通过 TronGrid v1 `transactions/{txid}/events` 读取交易日志，校验：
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

    /**
     * 查询并校验一笔 USDT 转账。
     *
     * @return array{state:string,confirmations:int,required_confirmations:int,txid:string,paid_units:int,paid_amount:string,block_number:int,raw:array<string,mixed>}
     */
    public function verify(Order $order, PaymentChannel $channel, string $txid): array
    {
        $txid = strtolower(trim($txid));
        if (! preg_match('/^[0-9a-f]{64}$/', $txid)) {
            throw new RuntimeException('交易哈希格式不正确（应为 64 位十六进制 TRON 交易哈希）');
        }
        $config = $this->configFor($channel);
        $meta = is_array($order->meta) ? $order->meta : [];
        $requiredUnits = (int) ($meta['pay_units'] ?? 0);
        if ($requiredUnits <= 0) {
            throw new RuntimeException('订单缺少应付金额信息，请重新下单');
        }

        $recipientHex = $this->addressToHex($config['wallet_address']);
        $base = $config['api_base'];

        $request = Http::acceptJson()->timeout(25);
        if ($config['api_key'] !== '') {
            $request = $request->withHeaders(['TRON-PRO-API-KEY' => $config['api_key']]);
        }
        try {
            $response = $request->get($base.'/v1/transactions/'.$txid.'/events', [
                'event_name' => 'Transfer',
                'limit' => 200,
            ]);
        } catch (\Throwable $e) {
            throw new RuntimeException('无法连接 TRON 链上查询服务，请稍后重试');
        }
        if (! $response->successful()) {
            if ($response->status() === 404) {
                throw new RuntimeException('未找到该交易，请确认交易哈希或等待交易上链');
            }
            throw new RuntimeException('查询 TRON 交易失败（HTTP '.$response->status().'），请稍后重试');
        }
        $events = $response->json('data');
        if (! is_array($events) || $events === []) {
            throw new RuntimeException('未找到该交易，或交易尚未上链；请确认交易哈希后重试');
        }

        $paidUnits = 0;
        $blockNumber = 0;
        $blockTimestamp = null;
        foreach ($events as $event) {
            if (! is_array($event) || ($event['event_name'] ?? '') !== 'Transfer') {
                continue;
            }
            $contract = (string) ($event['contract_address'] ?? '');
            if (strcasecmp($contract, $config['contract']) !== 0) {
                continue;
            }
            $result = is_array($event['result'] ?? null) ? $event['result'] : [];
            $to = $this->normalizeHexAddress((string) ($result['to'] ?? ''));
            if ($to === null || $to !== $recipientHex) {
                continue;
            }
            $value = $result['value'] ?? ($result['2'] ?? null);
            if (is_string($value) && str_starts_with(strtolower($value), '0x')) {
                $value = hexdec(substr($value, 2));
            }
            if (! is_numeric($value) || (int) $value <= 0) {
                continue;
            }
            $paidUnits += (int) $value;
            $blockNumber = max($blockNumber, (int) ($event['block_number'] ?? 0));
            $blockTimestamp = $event['block_timestamp'] ?? $blockTimestamp;
        }

        if ($paidUnits <= 0) {
            throw new RuntimeException('该交易中没有向本渠道收款地址转入 USDT 的记录，请核对交易哈希');
        }
        if ($paidUnits < $requiredUnits) {
            throw new RuntimeException(sprintf(
                '转账金额不足：订单应付 %.2f USDT，实际转入 %.2f USDT',
                $requiredUnits / 1_000_000,
                $paidUnits / 1_000_000,
            ));
        }

        $latestBlock = 0;
        try {
            $blockResponse = $request->withBody('{}', 'application/json')->send('POST', $base.'/wallet/getnowblock');
            if ($blockResponse->successful()) {
                $latestBlock = (int) $blockResponse->json('block_header.raw_data.number', 0);
            }
        } catch (\Throwable $e) {
            $latestBlock = 0;
        }
        if ($latestBlock <= 0) {
            throw new RuntimeException('无法获取 TRON 最新区块高度，请稍后重试');
        }
        $confirmations = max(0, $latestBlock - $blockNumber + 1);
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
            ],
        ];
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
