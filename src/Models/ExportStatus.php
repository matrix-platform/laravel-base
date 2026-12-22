<?php //>

namespace MatrixPlatform\Models;

enum ExportStatus: int {

    case Done = 3;
    case Failed = 4;
    case Queued = 1;
    case Running = 2;

}
