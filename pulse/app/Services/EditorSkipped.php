<?php

namespace App\Services;

/**
 * The OpenAI editor did not run or gave nothing usable (no key, monthly limit, outage,
 * cut-off or malformed reply). The article carries on with the local model's checks only.
 * A hold the editor asks for is a plain UnexpectedValueException instead.
 */
final class EditorSkipped extends \UnexpectedValueException
{
}
