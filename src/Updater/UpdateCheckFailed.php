<?php
/**
 * An update check that failed.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Updater;

use RuntimeException;

/**
 * GitHub couldn't be read. The message, escaped for HTML, is for the site's administrators.
 */
final class UpdateCheckFailed extends RuntimeException {
}
