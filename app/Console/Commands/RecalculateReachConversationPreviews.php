<?php

namespace App\Console\Commands;

use App\Models\ReachConversation;
use App\Models\ReachConversationMessage;
use App\Support\ReachConversationPreviewText;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Schema;

class RecalculateReachConversationPreviews extends Command
{
    protected $signature = 'reach:recalculate-conversation-previews
        {--dry-run : Report changed previews without writing them}
        {--limit= : Maximum number of conversations to inspect}';

    protected $description = 'Recalculate stored conversation previews from clean message body text or sanitized email HTML.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $limit = $this->option('limit');
        $limit = is_numeric($limit) ? max(0, (int) $limit) : 0;
        $checked = 0;
        $updated = 0;

        $query = ReachConversation::query()
            ->withoutGlobalScope(SoftDeletingScope::class)
            ->orderBy('id');
        if (Schema::hasColumn('reach_conversations', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }
        if ($limit > 0) {
            $query->limit($limit);
        }

        $query->chunkById(100, function ($conversations) use ($dryRun, $limit, &$checked, &$updated): bool {
            foreach ($conversations as $conversation) {
                if ($limit > 0 && $checked >= $limit) {
                    return false;
                }

                $checked++;

                $message = $conversation->messages()
                    ->where('kind', 'message')
                    ->orderByDesc('occurred_at')
                    ->orderByDesc('id')
                    ->first();

                $preview = $message instanceof ReachConversationMessage
                    ? ReachConversationPreviewText::fromBodies($message->text_body, $message->html_body)
                    : ReachConversationPreviewText::clean($conversation->preview);

                $current = ReachConversationPreviewText::clean($conversation->preview);
                if ($preview === $current) {
                    continue;
                }

                $updated++;
                $this->line(sprintf(
                    '[%s] conversation=%d preview="%s"',
                    $dryRun ? 'dry-run' : 'update',
                    $conversation->id,
                    (string) $preview
                ));

                if (! $dryRun) {
                    $conversation->forceFill(['preview' => $preview])->save();
                }
            }

            return true;
        });

        $this->info(sprintf('Done. checked=%d updated=%d dry_run=%s', $checked, $updated, $dryRun ? 'yes' : 'no'));

        return self::SUCCESS;
    }
}
