<?php

declare(strict_types=1);

namespace App\Application\Conversations\Jobs;

use App\Application\Conversations\Turns\ConversationTurns;
use App\Application\Messaging\RecordJob;

final class AnswerConversationJob extends RecordJob
{
    protected function table(): string
    {
        return 'conversations';
    }

    public function handle(ConversationTurns $turns): void
    {
        $turns->answer($this->recordId);
    }
}
