<?php //>

namespace Tests\Feature\Models;

use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use MatrixPlatform\Models\ManipulationLog;
use MatrixPlatform\Models\ResourceOverride;
use MatrixPlatform\Services\PreferenceService;
use MatrixPlatform\Support\CfgSchema;
use MatrixPlatform\Support\Resources;
use Tests\Factories\UserFactory;
use Tests\FeatureTestCase;

class SealedSettingsTest extends FeatureTestCase {

    private function record(): ResourceOverride {
        return ResourceOverride::query()->sole();
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(): array {
        return json_decode(strval(DB::table('base_resource_override')->value('data')), true);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function storePlain(array $data): void {
        $this->useCfg('gmail', ['host' => 'placeholder']);

        ResourceOverride::query()->update(['data' => json_encode($data)]);

        app(Resources::class)->forget();
    }

    public function test_only_the_secret_is_encrypted_in_the_table_and_both_read_back_as_given(): void {
        $this->useCfg('gmail', ['host' => 'smtp.test', 'password' => 'top-secret']);

        $this->assertSame('smtp.test', $this->stored()['host']);
        $this->assertStringNotContainsString('top-secret', $this->stored()['password']);
        $this->assertSame('top-secret', $this->record()->data['password']);
        $this->assertSame('top-secret', cfg('gmail.password'));
        $this->assertSame('smtp.test', cfg('gmail.host'));
    }

    public function test_an_empty_secret_stays_empty(): void {
        $this->useCfg('gmail', ['host' => 'smtp.test', 'password' => '']);

        $this->assertSame('', $this->stored()['password']);
        $this->assertSame('', cfg('gmail.password'));
    }

    public function test_the_cached_overrides_hold_no_plain_secret(): void {
        config()->set('matrix.resource-cache-enabled', true);
        config()->set('matrix.resource-cache-store', 'array');

        $this->useCfg('gmail', ['password' => 'top-secret']);

        $this->assertSame('top-secret', cfg('gmail.password'));

        $version = strval(Cache::store('array')->get('matrix:resources:overrides-version'));
        $cached = Cache::store('array')->get("matrix:resources:overrides:{$version}");

        $this->assertArrayHasKey('cfg/gmail', $cached);
        $this->assertStringNotContainsString('top-secret', strval(json_encode($cached)));
    }

    public function test_the_history_masks_the_secret_and_keeps_the_rest(): void {
        $this->useCfg('gmail', ['host' => 'smtp.test', 'password' => 'first-secret']);

        $record = $this->record();
        $record->data = ['host' => 'smtp.test', 'password' => 'second-secret'];

        $record->save();
        $record->delete();

        $logs = ManipulationLog::query()
            ->where('data_type', 'base_resource_override')
            ->orderBy('id')
            ->get();
        $masked = ['host' => 'smtp.test', 'password' => CfgSchema::MASK];

        $this->assertCount(3, $logs);
        $this->assertEquals($masked, array_get_value($logs[0]->after, 'data'));
        $this->assertEquals($masked, array_get_value($logs[1]->before, 'data'));
        $this->assertEquals($masked, array_get_value($logs[1]->after, 'data'));
        $this->assertEquals($masked, array_get_value($logs[2]->before, 'data'));
    }

    public function test_a_plain_secret_from_before_is_read_and_encrypted_at_the_next_save(): void {
        $this->storePlain(['password' => 'old-secret']);

        $this->assertSame('old-secret', cfg('gmail.password'));

        $record = $this->record();
        $record->data = $record->data;

        $record->save();

        $this->assertStringNotContainsString('old-secret', $this->stored()['password']);
        $this->assertSame('old-secret', $this->record()->data['password']);
        $this->assertStringNotContainsString('old-secret', strval(json_encode(ManipulationLog::query()->get())));
    }

    public function test_setting_the_same_values_again_changes_nothing(): void {
        $this->useCfg('gmail', ['host' => 'smtp.test', 'password' => 'top-secret']);

        $record = $this->record();
        $record->data = $record->data;

        $this->assertFalse($record->isDirty());

        $record->data = ['host' => 'other.test', 'password' => 'top-secret'];

        $this->assertTrue($record->isDirty());
    }

    public function test_a_secret_the_key_cannot_open_reads_as_empty_and_can_be_entered_again(): void {
        $this->useCfg('gmail', ['host' => 'smtp.test', 'password' => 'top-secret']);

        Crypt::swap(new Encrypter(random_bytes(32), 'AES-256-CBC'));
        app(Resources::class)->forget();

        $this->assertSame('', cfg('gmail.password'));
        $this->assertSame('smtp.test', cfg('gmail.host'));

        $record = $this->record();
        $record->data = ['host' => 'smtp.test', 'password' => 'entered-again'];

        $record->save();
        app(Resources::class)->forget();

        $this->assertSame('entered-again', cfg('gmail.password'));
    }

    public function test_a_secret_no_longer_declared_stays_encrypted_and_masked(): void {
        $this->useCfg('gmail', ['password' => 'top-secret']);

        ResourceOverride::query()->update(['bundle' => 'cfg/retired']);

        $record = $this->record();
        $record->data = ['note' => 'x', ...$record->data];

        $record->save();

        $this->assertStringNotContainsString('top-secret', $this->stored()['password']);

        $record->delete();

        $this->assertStringNotContainsString('top-secret', strval(json_encode(ManipulationLog::query()->get())));
    }

    public function test_a_secret_preference_is_encrypted_in_the_table(): void {
        $this->usePreferenceFixtures();

        $user = UserFactory::new()->createOne();

        app(PreferenceService::class)->save($user, ['token' => 'my-token', 'locale' => 'en'], true);

        $stored = json_decode(strval(DB::table('base_preference')->value('data')), true);

        $this->assertSame('en', $stored['locale']);
        $this->assertStringNotContainsString('my-token', $stored['token']);
        $this->assertSame('my-token', app(PreferenceService::class)->value($user, 'token'));
    }

}
