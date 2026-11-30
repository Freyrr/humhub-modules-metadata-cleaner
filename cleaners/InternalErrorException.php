<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\metadataCleaner\cleaners;

/**
 * An error of the module or of the server (a temporary file that cannot be
 * written, a missing PHP extension, a cleaned file that fails the final
 * check...), not a problem of the file itself. The file is always kept
 * unchanged, also when the "Reject the file" setting is selected.
 */
class InternalErrorException extends CleanerException
{
}
