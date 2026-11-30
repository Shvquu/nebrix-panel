<?php

declare(strict_types=1);

namespace Nebrix\Game;

use RuntimeException;

/**
 * A problem of the game catalog preset import whose message can be shown
 * to staff (missing preset, unknown location, an import that stopped).
 * Other exceptions (database, …) are logged and shown generically.
 */
final class PresetImportException extends RuntimeException
{
}
