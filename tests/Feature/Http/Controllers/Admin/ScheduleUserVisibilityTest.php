<?php //>

namespace Tests\Feature\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Testing\TestResponse;
use MatrixPlatform\Models\User;
use MatrixPlatform\Support\Metadata;
use MatrixPlatform\Support\MetadataRegistry;
use Tests\Factories\UserFactory;
use Tests\FeatureTestCase;
use Tests\Stubs\StubDeclaration;

class ScheduleUserVisibilityTest extends FeatureTestCase {

    private function admin(): string {
        return UserFactory::new()->createOne(['id' => 2, 'permissions' => ['user' => ['update' => true]]])->createToken();
    }

    private function schedulable(): void {
        app(MetadataRegistry::class)->register(User::class, new StubDeclaration(new Metadata('user', 'username', enable: 'enable_time', disable: 'disable_time')));
    }

    /**
     * @param array<string, mixed> $input
     * @return TestResponse<JsonResponse>
     */
    private function send(string $token, array $input): TestResponse {
        return $this->withToken($token)->postJson('admin/schedule/toggle', $input);
    }

    public function test_an_admin_cannot_tell_an_unmanageable_account_from_a_missing_one(): void {
        UserFactory::new()->createOne(['id' => User::ROOT]);

        $this->send($this->admin(), ['prefix' => 'user', 'id' => User::ROOT, 'enabled' => false])
            ->assertJson(['success' => false, 'code' => 404, 'error' => 'data-not-found']);
    }

    public function test_an_admin_cannot_disable_an_account_above_its_level_once_accounts_are_schedulable(): void {
        $this->schedulable();

        $root = UserFactory::new()->createOne(['id' => User::ROOT, 'enable_time' => now()->subDay()]);

        $this->send($this->admin(), ['prefix' => 'user', 'id' => $root->id, 'enabled' => false])
            ->assertJson(['success' => false, 'code' => 404, 'error' => 'data-not-found']);

        $this->assertNull($root->refresh()->disable_time);
    }

    public function test_an_admin_can_still_disable_a_manageable_account(): void {
        $this->schedulable();

        $regular = UserFactory::new()->createOne(['id' => 1002, 'enable_time' => now()->subDay()]);

        $this->send($this->admin(), ['prefix' => 'user', 'id' => $regular->id, 'enabled' => false])
            ->assertJsonPath('data.enabled', false);

        $this->assertNotNull($regular->refresh()->disable_time);
    }

}
