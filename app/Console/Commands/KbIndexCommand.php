<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\IndexPageCard;
use App\Models\PageCard;
use Illuminate\Console\Command;

class KbIndexCommand extends Command
{
    protected $signature = 'kb:index {--sync : Run the jobs inline instead of pushing them to the queue} {--card= : Index one page card by id}';

    protected $description = 'Build embeddings for page cards (question, summary and intent phrases).';

    public function handle(): int
    {
        $query = PageCard::query()->orderBy('id');

        if ($this->option('card') !== null) {
            $query->whereKey((int) $this->option('card'));
        }

        $cards = $query->pluck('id');

        if ($cards->isEmpty()) {
            $this->error('No page cards found. Run: php artisan db:seed --class=KbDemoSeeder');

            return self::FAILURE;
        }

        foreach ($cards as $id) {
            $this->option('sync')
                ? IndexPageCard::dispatchSync($id)
                : IndexPageCard::dispatch($id);
        }

        $this->info(sprintf(
            '%d page card(s) %s.',
            $cards->count(),
            $this->option('sync') ? 'indexed' : 'queued on the [kb] queue — run a worker',
        ));

        return self::SUCCESS;
    }
}
