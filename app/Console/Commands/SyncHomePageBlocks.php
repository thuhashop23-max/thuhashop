<?php

namespace App\Console\Commands;

use App\Models\Page;
use Illuminate\Console\Command;

class SyncHomePageBlocks extends Command
{
    protected $signature = 'page:sync-home-blocks';

    protected $description = 'Sync the home page builder blocks in DB to match all 5 real live HomePage sections.';

    public function handle(): int
    {
        $blocks = Page::defaultHomeBlocks();

        $page = Page::updateOrCreate(
            ['slug' => 'home'],
            [
                'title' => 'Home',
                'status' => 'published',
                'layout_type' => 'full_width',
                'blocks' => $blocks,
                'is_system' => true,
            ]
        );

        $this->info("Synced home page (#{$page->id}) with " . count($blocks) . ' live homepage sections.');
        foreach ($blocks as $b) {
            $this->line(" - {$b['id']} | type={$b['type']} | title={$b['title']}");
        }

        return self::SUCCESS;
    }
}
