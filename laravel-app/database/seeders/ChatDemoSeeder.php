<?php

namespace Database\Seeders;

use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Chat\ChatService;
use App\Tenancy\TenantContext;
use Illuminate\Database\Seeder;

/**
 * Demo rooms and a short conversation for the demo clinic and shop.
 * Idempotent, and safe to run on its own: `php artisan db:seed --class=ChatDemoSeeder`.
 *
 * Messages are written directly (not via ChatService::send) so seeding never
 * needs the websocket server.
 */
class ChatDemoSeeder extends Seeder
{
    /**
     * tenant slug => conversation as [author email, room slug, text]. Only Announcements keeps
     * history (every other room is live and stores nothing), so that is where the demo posts.
     */
    private const DEMO = [
        'acme-clinic' => [
            'messages' => [
                ['admin@clinic.test', 'announcements', 'Welcome to the clinic chat! Please keep patient details out of the open rooms.'],
                ['admin@clinic.test', 'announcements', 'Reminder: the clinic closes at 14:00 on Friday.'],
            ],
        ],
        'acme-market' => [
            'messages' => [
                ['admin@market.test', 'announcements', 'Flash sale starts Friday at 10:00. Stock up on headphones!'],
            ],
        ],
    ];

    public function __construct(
        private readonly ChatService $chat,
        private readonly TenantContext $context,
    ) {}

    public function run(): void
    {
        foreach (self::DEMO as $slug => $demo) {
            $tenant = Tenant::query()->where('slug', $slug)->first();

            if ($tenant !== null) {
                $this->context->runAs($tenant, fn () => $this->seedTenant($tenant, $demo));
            }
        }
    }

    /**
     * @param  array{messages: list<array{0: string, 1: string, 2: string}>}  $demo
     */
    private function seedTenant(Tenant $tenant, array $demo): void
    {
        // Global (live), Announcements, Admins and the theme's role rooms (idempotent, by slug)
        $this->chat->provisionDefaultRooms();

        // Only this organization's own messages: the global room is visible to everyone
        if (ChatMessage::query()->where('tenant_id', $tenant->id)->exists()) {
            return;
        }

        $rooms = ChatRoom::query()->pluck('id', 'slug');
        $users = User::query()->pluck('id', 'email');

        foreach ($demo['messages'] as $i => [$email, $room, $body]) {
            if (! isset($users[$email], $rooms[$room])) {
                continue;
            }

            // forceCreate: created_at is not mass assignable, but the demo backdates the conversation
            ChatMessage::query()->forceCreate([
                'tenant_id' => $tenant->id,
                'room_id' => $rooms[$room],
                'user_id' => $users[$email],
                'body' => $body,
                'created_at' => now()->subMinutes((count($demo['messages']) - $i) * 7),
            ]);
        }
    }
}
