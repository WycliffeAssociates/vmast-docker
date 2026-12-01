<?php

namespace Tests;

use Support\Facades\View;

/** Stands in for App\Domain\AMQPMailer (RabbitMQ): renders each email and keeps it in $sent. */
class FakeMailer
{
    /** @var array<int, array{view: ?string, to: array, subject: string, html: string, replyTo: ?string}> */
    public array $sent = [];

    public function sendHtml($html, $emails, $subject, $replyTo = null, $view = null): void
    {
        $this->sent[] = ['view' => $view, 'to' => $emails, 'subject' => $subject, 'html' => $html, 'replyTo' => $replyTo];
    }

    public function sendView($view, $data, $emails, $subject, $replyTo = null): void
    {
        $this->sendHtml(View::make($view, $data)->render(), $emails, $subject, $replyTo, $view);
    }
}
