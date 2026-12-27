<?php
declare(strict_types=1);

namespace App\Support;

/**
 * The code of a row became the ISBN of a multi-volume set (#427) after its book
 * had been chosen: nothing is written, the book is to be chosen again.
 */
final class SetRecordedMeanwhile extends \RuntimeException
{
}
