<?php
declare(strict_types=1);

namespace App\Support;

/** Another request is turning the same plugin on or off: nothing was done, try again later. */
final class PluginBusyException extends \RuntimeException
{
}
