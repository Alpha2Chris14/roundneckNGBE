<?php

namespace Tests\Feature;

use App\Mail\TemplatedMail;
use App\Models\Conversation;
use App\Models\Order;
use App\Models\Post;
use App\Models\Review;
use App\Services\Catalog\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\BuildsShop;
use Tests\TestCase;

class SupportContentTest extends TestCase
{
    use BuildsShop, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedShop();
    }

    public function test_guest_chat_end_to_end_with_staff_reply_and_metrics(): void
    {
        $res = $this->postJson('/api/v1/support/conversations', ['email' => 'g@example.com', 'name' => 'Guest', 'message' => 'Where is my parcel?'])->assertCreated();
        $token = $res->json('data.token');
        $id = $res->json('data.id');

        $agent = $this->staff(['support.view', 'support.reply']);
        $this->actingAsUser($agent)->getJson('/api/v1/admin/support/conversations')->assertOk()->assertJsonPath('data.0.unread_count', 1);
        $this->postJson("/api/v1/admin/support/conversations/$id/reply", ['message' => 'Internal: check DHL', 'internal' => true])->assertCreated();
        $this->postJson("/api/v1/admin/support/conversations/$id/reply", ['message' => 'It ships today!'])->assertCreated();
        $this->assertNotNull(Conversation::find($id)->first_response_at);
        $staffThread = $this->getJson("/api/v1/admin/support/conversations/$id")->assertOk();
        $this->assertArrayNotHasKey('token', $staffThread->json('data'));
        $staffThread->assertJsonCount(3, 'data.messages');

        $this->app['auth']->forgetGuards();
        $msgs = collect($this->getJson("/api/v1/support/conversations/$token")->assertOk()->json('data.messages'))->pluck('body')->all();
        $this->assertContains('It ships today!', $msgs);
        $this->assertNotContains('Internal: check DHL', $msgs);   // internal notes never reach the customer
        $this->getJson('/api/v1/support/conversations/cv_wrong')->assertStatus(404);
    }

    public function test_cannot_link_a_conversation_to_someone_elses_order(): void
    {
        $this->bankAccount();
        $number = $this->checkout($this->guestCart($this->product()))->assertCreated()->json('data.order.number');
        $this->postJson('/api/v1/support/conversations', ['email' => 'spy@example.com', 'message' => 'hi', 'order_number' => $number])->assertCreated();
        $this->assertNull(Conversation::first()->order_id);
    }

    public function test_agents_need_assign_permission_to_assign(): void
    {
        $this->postJson('/api/v1/support/conversations', ['email' => 'a@example.com', 'message' => 'hi'])->assertCreated();
        $id = Conversation::first()->id;
        $agent = $this->staff(['support.view', 'support.reply']);
        $this->actingAsUser($agent)->putJson("/api/v1/admin/support/conversations/$id", ['assigned_to' => $agent->id])->assertStatus(403);
        $boss = $this->staff(['support.view', 'support.reply', 'support.assign'], 'boss2@example.com');
        $this->actingAsUser($boss)->putJson("/api/v1/admin/support/conversations/$id", ['assigned_to' => $agent->id, 'status' => 'resolved'])->assertOk();
        $this->assertNotNull(Conversation::find($id)->resolved_at);
    }

    public function test_blog_draft_scheduled_and_published_visibility(): void
    {
        $writer = $this->staff(['content.view', 'content.manage'], 'w@example.com');
        $this->actingAsUser($writer);
        $this->postJson('/api/v1/admin/posts', ['title' => 'Draft one', 'body' => '<p>x</p>'])->assertCreated();
        $this->postJson('/api/v1/admin/posts', ['title' => 'Nope', 'body' => 'x', 'status' => 'published'])->assertStatus(403);   // needs content.publish

        $editor = $this->staff(['content.view', 'content.manage', 'content.publish'], 'e@example.com');
        $this->actingAsUser($editor);
        $this->postJson('/api/v1/admin/posts', ['title' => 'Live post', 'body' => '<p>hello</p>', 'status' => 'published'])->assertCreated();
        $this->postJson('/api/v1/admin/posts', ['title' => 'Later post', 'body' => 'x', 'status' => 'scheduled', 'published_at' => now()->addDay()->toDateTimeString()])->assertCreated();
        $this->postJson('/api/v1/admin/posts', ['title' => 'Sched no date', 'body' => 'x', 'status' => 'scheduled'])->assertStatus(422);

        $this->app['auth']->forgetGuards();
        $titles = collect($this->getJson('/api/v1/blog')->assertOk()->json('data'))->pluck('title')->all();
        $this->assertSame(['Live post'], $titles);
        $this->getJson('/api/v1/blog/draft-one')->assertStatus(404);

        $draft = Post::where('slug', 'draft-one')->first();
        $this->getJson("/api/v1/blog/draft-one?preview={$draft->preview_token}")->assertOk();
        $this->getJson('/api/v1/blog/draft-one?preview=wrong')->assertStatus(404);

        Post::where('slug', 'later-post')->update(['published_at' => now()->subMinute()]);
        $this->artisan('shop:publish-posts')->assertSuccessful();
        $this->assertSame('published', Post::where('slug', 'later-post')->value('status'));
    }

    public function test_post_revisions_can_be_restored(): void
    {
        $this->actingAsUser($this->owner());
        $id = $this->postJson('/api/v1/admin/posts', ['title' => 'V1', 'body' => '<p>one</p>'])->json('data.id');
        $this->putJson("/api/v1/admin/posts/$id", ['title' => 'V2', 'body' => '<p>two</p>'])->assertOk();
        $rev = $this->getJson("/api/v1/admin/posts/$id/revisions")->assertOk()->json('data.0.id');
        $this->postJson("/api/v1/admin/posts/$id/revisions/$rev/restore")->assertOk();
        $this->assertSame('V1', Post::find($id)->title);
    }

    public function test_reviews_only_from_verified_buyers_and_need_moderation(): void
    {
        $this->bankAccount();
        $v = $this->product(['name' => 'Reviewable'], 5);
        $slug = $v->product->slug;
        $buyer = $this->customer('buyer@example.com');
        $this->actingAsUser($buyer)->postJson("/api/v1/products/$slug/reviews", ['rating' => 5])->assertStatus(403);   // has not bought it

        $token = $this->guestCart($v);
        $this->checkout($token)->assertCreated();
        Order::query()->update(['user_id' => $buyer->id, 'payment_status' => 'paid', 'status' => 'delivered']);
        $this->postJson("/api/v1/products/$slug/reviews", ['rating' => 4, 'title' => 'Good', 'body' => 'Nice'])->assertCreated();
        $this->postJson("/api/v1/products/$slug/reviews", ['rating' => 4])->assertStatus(422);   // one review per product

        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/products/$slug/reviews")->assertJsonCount(0, 'data');   // pending: not public
        $mod = $this->staff(['reviews.moderate'], 'mod@example.com');
        $rid = Review::first()->id;
        $this->actingAsUser($mod)->postJson("/api/v1/admin/reviews/$rid/moderate", ['status' => 'approved'])->assertOk();
        $this->app['auth']->forgetGuards();
        $res = $this->getJson("/api/v1/products/$slug/reviews")->assertJsonCount(1, 'data');
        $this->assertEquals(4, $res->json('meta.avg'));
    }

    public function test_notification_templates_are_customisable_and_sent(): void
    {
        Mail::fake();
        $this->bankAccount();
        $admin = $this->staff(['notifications.templates']);
        $this->actingAsUser($admin)->putJson('/api/v1/admin/notification-templates/order.placed', ['subject' => 'Thanks {{name}}! #{{order_number}}', 'body' => 'We got it: {{total}}'])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->checkout($this->guestCart($this->product()))->assertCreated();
        Mail::assertQueued(TemplatedMail::class, fn ($m) => str_starts_with($m->mailSubject, 'Thanks Jane! #SO-') && $m->hasTo('buyer@example.com'));
    }

    public function test_staff_get_in_app_alerts_for_new_orders_and_transfers(): void
    {
        $this->bankAccount();
        $verifier = $this->staff(['orders.view', 'payments.verify_transfer']);
        $uninterested = $this->staff(['products.view'], 'pv@example.com');
        $this->checkout($this->guestCart($this->product()))->assertCreated();
        $this->assertSame(1, $verifier->unreadNotifications()->count());
        $this->assertSame(0, $uninterested->unreadNotifications()->count());

        $this->actingAsUser($verifier)->getJson('/api/v1/admin/notifications')->assertOk()->assertJsonPath('unread', 1);
        $this->postJson('/api/v1/admin/notifications/read-all')->assertOk();
        $this->assertSame(0, $verifier->unreadNotifications()->count());
    }

    public function test_low_stock_raises_an_alert_when_a_sale_drops_stock_below_threshold(): void
    {
        $alerts = $this->staff(['inventory.view']);
        $v = $this->product(['low_stock_threshold' => 3], 5);
        $inv = app(InventoryService::class);
        $inv->reserve($v, 3);
        $inv->commit($v->fresh('product'), 3, 1);   // 2 left <= 3
        $this->assertSame(1, $alerts->unreadNotifications()->where('data->kind', 'stock.low')->count());
    }
}
