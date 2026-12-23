<?php
/**
 * Удаление данных плагина NigmaPress Проверка почты.
 *
 * @package NigmaPress\MailCheck
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

$npe_mail_uninstall_site = static function (): void {
    global $wpdb;

    delete_option( 'npe_mail_last_report' );

    $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM {$wpdb->options}
             WHERE option_name LIKE %s
                OR option_name LIKE %s",
            $wpdb->esc_like( '_transient_npe_mail_' ) . '%',
            $wpdb->esc_like( '_transient_timeout_npe_mail_' ) . '%'
        )
    );
};

if ( is_multisite() ) {
    $npe_mail_sites = get_sites(
        array(
            'fields' => 'ids',
            'number' => 0,
        )
    );

    foreach ( (array) $npe_mail_sites as $npe_mail_site_id ) {
        if ( switch_to_blog( (int) $npe_mail_site_id ) ) {
            $npe_mail_uninstall_site();
            restore_current_blog();
        }
    }
} else {
    $npe_mail_uninstall_site();
}

unset( $npe_mail_uninstall_site );
