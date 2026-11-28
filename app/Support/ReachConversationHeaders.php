<?php

namespace App\Support;

final class ReachConversationHeaders
{
    public const CONVERSATION_UUID = 'X-Reach-Conversation-Uuid';

    public const MESSAGE_UUID = 'X-Reach-Conversation-Message-Uuid';

    public const SCOPE = 'X-Reach-Conversation-Scope';

    public const GYM_ID = 'X-Reach-Conversation-Gym-Id';

    private function __construct()
    {
    }
}
