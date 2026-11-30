<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class TemplatedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public string $mailSubject, public string $mailBody) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->mailSubject);
    }

    public function content(): Content
    {
        // Body is plain text from an admin-editable template: escape, then keep line breaks.
        return new Content(htmlString: '<div style="font-family:Arial,sans-serif;font-size:15px;line-height:1.5">'.nl2br(e($this->mailBody)).'</div>');
    }
}
