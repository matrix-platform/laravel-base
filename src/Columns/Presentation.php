<?php //>

namespace MatrixPlatform\Columns;

enum Presentation: string {

    case Composite = 'composite';
    case Count = 'count';
    case DriveFile = 'drive-file';
    case DriveImage = 'drive-image';
    case Hidden = 'hidden';
    case Lookup = 'lookup';
    case MultiSelect = 'multi-select';
    case Password = 'password';
    case Plain = 'plain';
    case Select = 'select';
    case Switch = 'switch';

    public static function concealed(self|string|null $presentation): bool {
        return $presentation === self::Hidden || $presentation === self::Password;
    }

    public static function listable(self|string|null $presentation): bool {
        return !is_string($presentation) && $presentation !== self::Composite && !self::concealed($presentation);
    }

}
