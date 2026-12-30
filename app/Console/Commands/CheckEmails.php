<?php

namespace App\Console\Commands;

use App\Models\EmailTemplate;
use App\Support\EmailDesigns;
use Illuminate\Console\Command;

/** Run after an upload: tells whether every picture and template of the emails reached this server. Changes nothing. */
class CheckEmails extends Command
{
    protected $signature = 'emails:check';

    protected $description = 'Check that all email pictures and templates are on this server.';

    public function handle(): int
    {
        $pictures = array_keys(require resource_path('email/pictures.php'));
        $missing = array_filter($pictures, fn ($name) => ! is_file(public_path("images/email/{$name}.png")) || ! filesize(public_path("images/email/{$name}.png")));
        $this->line('Pictures: ' . (count($pictures) - count($missing)) . ' of ' . count($pictures));
        foreach ($missing as $name) {
            $this->warn("  missing: public/images/email/{$name}.png");
        }

        $have = EmailTemplate::query()->whereIn('event_key', array_keys(EmailDesigns::all()))->where('status', 'published')
            ->get(['event_key', 'audience'])->map(fn ($t) => $t->event_key . ' (' . $t->audience . ')')->all();
        $need = collect(array_keys(EmailDesigns::all()))->crossJoin(['customer', 'business'])->map(fn ($p) => "{$p[0]} ({$p[1]})")->all();
        $gone = array_diff($need, $have);
        $this->line('Templates: ' . (count($need) - count($gone)) . ' of ' . count($need));
        foreach ($gone as $name) {
            $this->warn("  missing or not published: {$name}");
        }

        if ($missing || $gone) {
            $this->error('The emails are not complete on this server.');

            return self::FAILURE;
        }
        $this->info('All email pictures and templates are here.');

        return self::SUCCESS;
    }
}
