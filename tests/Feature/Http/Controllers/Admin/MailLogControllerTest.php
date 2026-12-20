<?php //>

namespace Tests\Feature\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use MatrixPlatform\Jobs\SendMessageJob;
use MatrixPlatform\Messaging\MessageStatus;
use MatrixPlatform\Models\MailLog;
use MatrixPlatform\Models\MessageLog;
use MatrixPlatform\Models\User;
use MatrixPlatform\Services\Messaging\MailService;
use Tests\Factories\UserFactory;
use Tests\FeatureTestCase;

class MailLogControllerTest extends FeatureTestCase {

    private string $token;

    protected function setUp(): void {
        parent::setUp();

        Queue::fake();

        $this->useMessagingFixtures();

        $this->token = UserFactory::new()->createOne(['id' => User::ROOT])->createToken();
    }

    private function mail(): MailService {
        return app(MailService::class);
    }

    private function schedule(): MessageLog {
        return $this->mail()->schedule(now(), 'alice@example.com', 'welcome', ['name' => 'Alice']);
    }

    /**
     * @param array<string, mixed> $input
     * @return TestResponse<JsonResponse>
     */
    private function send(string $uri, array $input = []): TestResponse {
        return $this->withToken($this->token)->postJson($uri, $input);
    }

    public function test_the_listing_reports_each_logs_fields(): void {
        $this->schedule();

        $response = $this->send('admin/mail-log');

        $response->assertJsonPath('data.rows.0.subject', 'Welcome Alice');
        $response->assertJsonPath('data.rows.0.receiver', 'alice@example.com');
        $response->assertJsonPath('data.rows.0.provider', 'stub');
    }

    public function test_the_listing_shows_the_newest_log_first(): void {
        $this->schedule();
        $latest = $this->mail()->schedule(now(), 'bob@example.com', 'welcome', ['name' => 'Bob']);

        $this->send('admin/mail-log')->assertJsonPath('data.rows.0.id', $latest->id);
    }

    public function test_the_template_is_an_optional_column_that_can_be_filtered(): void {
        $this->schedule();

        $response = $this->send('admin/mail-log', ['filters' => ['template' => ['op' => 'contains', 'value' => 'welc']]]);
        $columns = array_column($response->json('data.columns'), null, 'name');

        $response->assertJsonPath('data.rows.0.template', 'welcome');
        $this->assertSame([false, 'contains'], [$columns['template']['default'], $columns['template']['op']]);
        $this->send('admin/mail-log', ['filters' => ['template' => ['op' => 'contains', 'value' => 'nope']]])->assertJsonCount(0, 'data.rows');
    }

    public function test_the_record_is_read_only_and_shows_the_content_in_the_editor(): void {
        $log = $this->schedule();

        $columns = array_column($this->send("admin/mail-log/{$log->id}")->json('data.columns'), null, 'name');

        $this->assertNotContains(true, array_column($columns, 'writable'));
        $this->assertSame('editor', $columns['content']['presentation']);
    }

    public function test_the_row_actions_never_include_log_since_message_logs_are_not_traceable(): void {
        $this->schedule();

        $this->assertNotContains('log', $this->send('admin/mail-log')->json('data.rows.0.actions'));
    }

    public function test_resend_copies_the_log_and_queues_it(): void {
        $log = $this->schedule();

        $log->status = MessageStatus::Success;

        $log->save();

        Queue::fake();

        $resentId = $this->send("admin/mail-log/{$log->id}/resend")->json('data.id');

        $this->assertNotSame($log->id, $resentId);
        $this->assertSame(MessageStatus::Scheduled, MailLog::query()->whereKey($resentId)->firstOrFail()->status);

        Queue::assertPushed(SendMessageJob::class, fn (SendMessageJob $job) => $job->channel === 'mail');
    }

    public function test_resending_a_log_that_is_still_scheduled_is_refused(): void {
        $log = $this->mail()->schedule(now()->addDay(), 'alice@example.com', 'welcome', ['name' => 'Alice']);
        $count = MailLog::query()->count();

        $this->send("admin/mail-log/{$log->id}/resend")->assertJson(['success' => false, 'error' => 'message-still-scheduled']);

        $this->assertSame($count, MailLog::query()->count());
    }

    public function test_cancel_marks_a_scheduled_log_as_failed(): void {
        $log = $this->mail()->schedule(now()->addDay(), 'alice@example.com', 'welcome', ['name' => 'Alice']);

        $this->send("admin/mail-log/{$log->id}/cancel")->assertJsonPath('success', true);

        $this->assertSame(MessageStatus::Failed, MailLog::query()->whereKey($log->id)->firstOrFail()->status);
    }

    public function test_a_scheduled_log_offers_cancelling_but_not_resending(): void {
        $this->mail()->schedule(now()->addDay(), 'alice@example.com', 'welcome', ['name' => 'Alice']);

        $actions = $this->send('admin/mail-log')->json('data.rows.0.actions');

        $this->assertContains('cancel-message', $actions);
        $this->assertNotContains('resend', $actions);
    }

    public function test_a_sent_log_offers_resending_but_not_cancelling(): void {
        $log = $this->schedule();

        $log->status = MessageStatus::Success;

        $log->save();

        $actions = $this->send('admin/mail-log')->json('data.rows.0.actions');

        $this->assertContains('resend', $actions);
        $this->assertNotContains('cancel-message', $actions);
    }

    public function test_the_row_action_definitions_point_at_the_message_endpoints(): void {
        $this->schedule();

        $definitions = $this->send('admin/mail-log')->json('data.actions.row');
        $urls = array_column($definitions, 'url', 'type');

        $this->assertSame('mail-log/{id}/resend', $urls['resend']);
        $this->assertSame('mail-log/{id}/cancel', $urls['cancel-message']);
    }

    public function test_the_write_actions_are_unreachable_because_they_carry_no_menu_entry(): void {
        $this->send('admin/mail-log/insert')->assertJson(['success' => false, 'code' => 404, 'error' => 'endpoint-not-found']);
    }

}
