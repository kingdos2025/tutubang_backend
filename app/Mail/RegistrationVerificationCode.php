<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * 注册邮箱验证码邮件（同步发送，避免依赖队列 worker）。
 */
class RegistrationVerificationCode extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly string $code,
        public readonly int $ttlMinutes = 10,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '【药草88号】邮箱注册验证码',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.registration-verification-code',
            text: 'emails.registration-verification-code-text',
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
