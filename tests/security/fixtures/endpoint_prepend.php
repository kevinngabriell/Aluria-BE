<?php
/**
 * Loaded before every child endpoint process (php -d auto_prepend_file=..., see RegistrationFlowTest).
 * It only sets what a constant must be before v2/config.php loads: the breach lookup (HIBP) is off,
 * so no test calls an outside service.
 */
if (!defined('PASSWORD_BREACH_CHECK')) {
    define('PASSWORD_BREACH_CHECK', false);
}
