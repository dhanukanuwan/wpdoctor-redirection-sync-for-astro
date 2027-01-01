<?php
/**
 * An update check that failed.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync\Updater;

use RuntimeException;

/**
 * GitHub couldn't be read. The message, escaped for HTML, is for the site's administrators.
 */
final class UpdateCheckFailed extends RuntimeException {
}
