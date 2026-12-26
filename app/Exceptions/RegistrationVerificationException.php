<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * 注册邮箱验证码相关的业务异常：携带 HTTP 状态码与可选的重试等待秒数。
 */
class RegistrationVerificationException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 422,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }
}
