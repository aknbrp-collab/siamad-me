<?php

namespace App\Console\Commands;

use App\Jobs\Cms\CheckArticle;
use App\Jobs\Cms\SendLegalAnswer;
use App\Models\Article;
use App\Models\LegalAnswer;
use App\Support\Cms\CmsClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Daily: ask the CMS for the review status and website link of every article
 * it has received (spec §3.2), so authors see whether it is online. Approved
 * Tanya Hukum answers the CMS never accepted are sent again (after-deploy v2
 * D71): the connection was off, or a restore emptied the queue.
 */
#[Signature('siakad:cms-check')]
#[Description('Read the CMS review status of every article sent to the website, and send approved Tanya Hukum answers that did not arrive')]
class CheckCmsArticles extends Command
{
    public function handle(): int
    {
        if (! CmsClient::enabled()) {
            $this->info('The CMS integration is off (CMS_WEBHOOK_URL / CMS_WEBHOOK_SECRET).');

            return self::SUCCESS;
        }

        $ids = Article::query()->whereNotNull('cms_sent_at')->pluck('id');
        $ids->each(fn (int $id) => CheckArticle::dispatch($id));

        // Two hours: longer than the retries of a send that is still under way.
        $answers = LegalAnswer::query()->where('status', 'approved')->where('updated_at', '<', now()->subHours(2))->pluck('id');
        $answers->each(fn (int $id) => SendLegalAnswer::dispatch($id));

        $this->info("Queued {$ids->count()} status checks and {$answers->count()} Tanya Hukum answers.");

        return self::SUCCESS;
    }
}
