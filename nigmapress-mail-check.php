<?php
/**
 * Plugin Name:       Проверка почты от NigmaPress
 * Description:       Проверка почты с упором на Contact Form 7: формы, активные SMTP-плагины и конфликты хуков, PHPMailer, DNS домена (MX, SPF, DMARC, DKIM, PTR
 * Version:           1.1.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            NigmaPress
 * Author URI:        https://nigmapress.su/
 * Text Domain:       nigmapress-mail-check
 * License:           GPL-2.0-or-later
 * NPP-Addon:         nigmapress-events
 *
 * @package NigmaPress\MailCheck
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'NPE_MAIL_VERSION', '1.1.0' );
define( 'NPE_MAIL_FILE', __FILE__ );
define( 'NPE_MAIL_DIR', plugin_dir_path( __FILE__ ) );

require_once NPE_MAIL_DIR . 'includes/class-npe-mail-cf7.php';
require_once NPE_MAIL_DIR . 'includes/class-npe-mail-diagnostics.php';
require_once NPE_MAIL_DIR . 'includes/class-npe-mail-dns.php';
require_once NPE_MAIL_DIR . 'includes/class-npe-mail-sender.php';
require_once NPE_MAIL_DIR . 'includes/class-npe-mail-worker.php';
require_once NPE_MAIL_DIR . 'includes/class-npe-mail-admin.php';
require_once NPE_MAIL_DIR . 'includes/class-npe-mail-health.php';

add_action(
    'plugins_loaded',
    static function () {
        if ( is_admin() ) {
            new \NigmaPress\MailCheck\Admin();
        }
    },
    20
);

// Фильтр npe_health_checks регистрируется сразу, чтобы порядок загрузки
// nigmapress-events не влиял на появление проверки. Сами проверки не запускаются.
new \NigmaPress\MailCheck\Health_Integration();
