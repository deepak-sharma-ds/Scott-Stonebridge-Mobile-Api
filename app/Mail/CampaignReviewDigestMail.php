<?php

namespace App\Mail;

use App\Models\CampaignDelivery;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

/**
 * Admin digest of campaign deliveries held in Needs Review (entry alert and
 * reminders). Never sent to customers.
 */
class CampaignReviewDigestMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  Collection<int,CampaignDelivery>  $deliveries
     */
    public function __construct(
        public Collection $deliveries,
        public string $label,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '[Scott Stonebridge] Campaign deliveries need review ('.$this->deliveries->count().') — '.$this->label,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.campaign-review-digest',
            with: [
                'deliveries' => $this->deliveries,
                'label' => $this->label,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
