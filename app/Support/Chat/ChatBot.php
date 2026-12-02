<?php

namespace App\Support\Chat;

use App\Http\Controllers\Api\ChatController;
use App\Models\Chat;
use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\Organization;
use App\Models\User;
use App\Support\Files\AttachmentUploader;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * "EzBizi" in Chat: the account reports and answers come from (Grok, 12-01:
 * WhatsApp reports move to EzChat, Jose's plan).
 *
 * One bot per organization, because a chat and its members belong to one
 * organization. It is a user row that can never sign in: inactive (Jose
 * 11-27, deactivated means no login), no role, a random password nobody
 * holds, and an address under `.invalid` that can receive nothing. Inactive
 * also keeps it out of Chat's contacts and the automatic groups.
 *
 * A message someone writes to the bot fires ChatBotMessageReceived; Grok
 * listens to it for staff Q&A.
 */
final class ChatBot
{
    public const NAME = 'EzBizi';

    /** Every bot's address ends here: `{organization id}@bot.ezbizi.invalid`. */
    public const DOMAIN = 'bot.ezbizi.invalid';

    /** This organization's bot, made the first time it is needed. */
    public static function for(string $organizationId): User
    {
        $email = $organizationId.'@'.self::DOMAIN;

        return self::inTenant($organizationId, function () use ($email, $organizationId) {
            $bot = User::query()->where('email', $email)->first();
            if ($bot !== null) {
                return $bot;
            }
            $bot = new User;
            $bot->forceFill([
                'organization_id' => $organizationId,
                'name' => self::NAME,
                'email' => $email,
                'password' => bin2hex(random_bytes(32)),
                'is_active' => false,
            ])->save();

            return $bot;
        });
    }

    public static function isBot(User|string|null $user): bool
    {
        $email = $user instanceof User ? $user->email : null;
        if (is_string($user)) {
            $email = User::query()->withoutGlobalScopes()->whereKey($user)->value('email');
        }

        return is_string($email) && str_ends_with($email, '@'.self::DOMAIN);
    }

    /**
     * Post to $to's direct chat with the bot, with an optional PDF, and push it
     * as any message is pushed (EzChat and EzBizi, muted chats stay quiet).
     */
    public static function post(User $to, string $text, ?string $pdfBytes = null, ?string $filename = null): ChatMessage
    {
        return self::inTenant($to->organization_id, function () use ($to, $text, $pdfBytes, $filename) {
            $bot = self::for($to->organization_id);
            $chat = self::chatWith($to, $bot);

            $message = DB::transaction(function () use ($chat, $bot, $text, $pdfBytes, $filename) {
                $message = ChatMessage::query()->create([
                    'organization_id' => $chat->organization_id,
                    'chat_id' => $chat->id,
                    'sender_id' => $bot->id,
                    'kind' => $pdfBytes === null ? 'text' : 'file',
                    'body' => trim($text) === '' ? null : $text,
                ]);
                if ($pdfBytes !== null) {
                    $path = tempnam(sys_get_temp_dir(), 'chatbot');
                    file_put_contents($path, $pdfBytes);
                    try {
                        $name = $filename ?? 'report.pdf';
                        app(AttachmentUploader::class)->upload($bot, $message,
                            new UploadedFile($path, $name, 'application/pdf', null, true), 'chat_messages');
                    } finally {
                        @unlink($path);
                    }
                }

                return $message;
            });

            app(ChatController::class)->delivered($chat, $message);

            return $message;
        });
    }

    /**
     * True once $to has opened the bot's chat on or after its first message:
     * the report reached them in Chat, not just the server. (delivered_at
     * moves when the chat is opened; see ChatController::messages.)
     */
    public static function received(User $to): bool
    {
        return self::inTenant($to->organization_id, function () use ($to) {
            $bot = User::query()->where('email', $to->organization_id.'@'.self::DOMAIN)->first();
            if ($bot === null) {
                return false;
            }
            $chat = Chat::query()->where('direct_key', Chat::directKey($to->id, $bot->id))->first();
            $first = $chat?->messages()->where('sender_id', $bot->id)->min('created_at');
            if ($first === null) {
                return false;
            }
            $member = ChatMember::query()->where('chat_id', $chat->id)->where('user_id', $to->id)->first();

            return $member?->delivered_at !== null && $member->delivered_at->gte($first);
        });
    }

    private static function chatWith(User $to, User $bot): Chat
    {
        return DB::transaction(function () use ($to, $bot) {
            $key = Chat::directKey($to->id, $bot->id);
            $chat = Chat::query()->where('direct_key', $key)->lockForUpdate()->first()
                ?? Chat::query()->create([
                    'organization_id' => $to->organization_id,
                    'type' => 'direct',
                    'direct_key' => $key,
                    'created_by' => $bot->id,
                ]);
            foreach ([$bot, $to] as $person) {
                ChatMember::query()->firstOrCreate(
                    ['chat_id' => $chat->id, 'user_id' => $person->id],
                    ['organization_id' => $chat->organization_id],
                )->forceFill(['left_at' => null])->save();
            }

            return $chat;
        });
    }

    /** In $organizationId's tenant: callers are schedulers and jobs as often as requests. */
    private static function inTenant(string $organizationId, callable $callback): mixed
    {
        $tenant = app(TenantContext::class);
        if ($tenant->id() === $organizationId) {
            return $callback();
        }

        return $tenant->run(Organization::query()->findOrFail($organizationId), $callback);
    }
}
