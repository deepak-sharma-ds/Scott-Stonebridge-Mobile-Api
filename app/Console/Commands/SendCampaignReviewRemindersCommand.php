<?php

namespace App\Console\Commands;

use App\Services\CampaignEmail\CampaignReviewDigestService;
use Illuminate\Console\Command;

class SendCampaignReviewRemindersCommand extends Command
{
    protected $signature = 'campaign-emails:send-review-reminders';

    protected $description = 'Email the admin a digest of campaign deliveries still held in Needs Review when a reminder is due';

    public function handle(CampaignReviewDigestService $digests): int
    {
        $sent = $digests->sendDueReminders();

        $this->info($sent > 0 ? 'Sent a Needs Review reminder digest.' : 'No Needs Review reminders due.');

        return self::SUCCESS;
    }
}
