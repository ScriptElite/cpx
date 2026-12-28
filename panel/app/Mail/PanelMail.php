<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * 面板发出的一封纯文本邮件：通知、测试消息以及
 * 管理员邀请。
 */
class PanelMail extends Mailable
{
    use Queueable;

    public function __construct(public string $title, public string $body) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->title);
    }

    public function content(): Content
    {
        return new Content(text: 'mail.panel');
    }
}
