<?php

declare(strict_types=1);

namespace Nebrix\Live\Query;

/** A game server did not answer a status query in time or answered with something unusable. */
final class QueryException extends \RuntimeException
{
}
