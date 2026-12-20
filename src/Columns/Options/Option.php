<?php //>

namespace MatrixPlatform\Columns\Options;

class Option {

    /**
     * @param list<Option> $options
     * @return list<Option>
     */
    public static function flatten(array $options): array {
        $flattened = [];

        foreach ($options as $option) {
            if ($option->selectable) {
                $flattened[] = $option;
            }

            array_push($flattened, ...self::flatten($option->children));
        }

        return $flattened;
    }

    /**
     * @param list<Option> $children
     */
    public function __construct(
        public readonly array $children,
        public readonly int|string $id,
        public readonly int $ranking,
        public readonly string $title,
        public readonly bool $deleted = false,
        public readonly bool $selectable = true
    ) {}

}
