<?php

namespace App\Console\Commands;

use App\Models\Post;
use Illuminate\Console\Command;

class PublishPosts extends Command
{
    protected $signature = 'shop:publish-posts';
    protected $description = 'Publish scheduled blog posts whose time has come.';

    public function handle(): int
    {
        $n = Post::where('status', 'scheduled')->where('published_at', '<=', now())->update(['status' => 'published']);
        $this->info("Published $n posts.");
        return self::SUCCESS;
    }
}
