<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class CustomerWelcomeMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $name, public int $claimedOrders) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Welcome to NEXF Lifestyle');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.customer-welcome');
    }
}
