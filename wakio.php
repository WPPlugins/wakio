<?php
/**
 * Plugin Name: Wakio Email
 * Description: Sends every email this site produces through Wakio.
 * Version: 0.1.4
 * Requires at least: 5.7
 * Requires PHP: 7.4
 * Author: Wakio
 * Author URI: https://wakio.net
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wakio
 *
 * @package Wakio
 */

defined( 'ABSPATH' ) || exit;

define( 'WAKIO_VERSION', '0.1.4' );
define( 'WAKIO_PLUGIN_FILE', __FILE__ );

require_once __DIR__ . '/includes/class-wakio-refusal.php';
require_once __DIR__ . '/includes/class-wakio-request.php';
require_once __DIR__ . '/includes/class-wakio-client.php';
require_once __DIR__ . '/includes/class-wakio-settings.php';
require_once __DIR__ . '/includes/class-wakio-mailer.php';

Wakio\Mailer::hook();
Wakio\Settings::hook();
