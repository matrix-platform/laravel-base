<?php //>

namespace MatrixPlatform\Services\Admin\Shared;

use MatrixPlatform\Support\MetadataRegistry;
use MatrixPlatform\Support\Schedule;

class ScheduleService {

    public function __construct(private SharedModelResolver $resolver) {}

    /**
     * @return array<string, mixed>
     */
    public function toggle(string $prefix, int $id, bool $enabled): array {
        $model = $this->resolver->resolve($prefix, $id, 'update');
        $schedule = app(MetadataRegistry::class)->of($model::class)?->schedule();

        if ($schedule === null) {
            invalid('prefix', 'schedule-not-supported');
        }

        [$enable, $disable] = $schedule;

        if (Schedule::toggle($model, $enable, $disable, $enabled)) {
            $model->save();
        }

        return ['enabled' => $enabled];
    }

}
