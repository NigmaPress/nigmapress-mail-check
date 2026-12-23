<?php
/**
 * Страница настроек и AJAX-эндпоинты запуска worker'а (только по кнопке).
 *
 * @package NigmaPress\MailCheck
 */

namespace NigmaPress\MailCheck;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Admin {

    const PAGE_SLUG = 'nigmapress-mail-check-settings';
    const JOB_TTL   = 900;

    public function __construct() {
        add_action( 'admin_menu', array( $this, 'add_settings_page' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
        add_action( 'wp_ajax_npe_mail_start', array( $this, 'ajax_start' ) );
        add_action( 'wp_ajax_npe_mail_step', array( $this, 'ajax_step' ) );
        add_filter( 'plugin_action_links_' . plugin_basename( NPE_MAIL_FILE ), array( $this, 'add_action_links' ) );
    }

    public function add_settings_page(): void {
        add_options_page(
            'Проверка почты от NigmaPress',
            'NigmaPress: Проверка почты',
            'manage_options',
            self::PAGE_SLUG,
            array( $this, 'render_page' )
        );
    }

    /**
     * @param array<int, string> $links
     * @return array<int, string>
     */
    public function add_action_links( $links ): array {
        $links = is_array( $links ) ? $links : array();
        $url   = admin_url( 'options-general.php?page=' . self::PAGE_SLUG );

        array_unshift(
            $links,
            '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Проверка почты', 'nigmapress-mail-check' ) . '</a>'
        );

        return $links;
    }

    /**
     * @param string $hook
     */
    public function enqueue_assets( $hook ): void {
        if ( 'settings_page_' . self::PAGE_SLUG !== $hook ) {
            return;
        }

        wp_enqueue_style(
            'npe-mail-admin',
            plugins_url( 'assets/admin.css', NPE_MAIL_FILE ),
            array(),
            NPE_MAIL_VERSION
        );

        wp_enqueue_script(
            'npe-mail-admin',
            plugins_url( 'assets/admin.js', NPE_MAIL_FILE ),
            array(),
            NPE_MAIL_VERSION,
            true
        );

        wp_localize_script(
            'npe-mail-admin',
            'NpeMailCheck',
            array(
                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                'nonce'   => wp_create_nonce( 'npe_mail_run' ),
                'steps'   => Worker::steps(),
                'labels'  => Worker::step_labels(),
                'i18n'    => array(
                    'running'      => 'Идёт проверка…',
                    'error'        => 'Не удалось завершить проверку',
                    'networkError' => 'Ошибка сети при обращении к серверу.',
                    'reload'       => 'Проверка завершена, обновляем отчёт…',
                ),
            )
        );
    }

    public function render_page(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $last_report      = Worker::last_report();
        $admin_email      = (string) get_option( 'admin_email', '' );
        $last_selector    = isset( $last_report['dkim_selector'] ) ? (string) $last_report['dkim_selector'] : '';
        $health_supported = Health_Integration::parent_supports();

        include NPE_MAIL_DIR . 'templates/admin-page.php';
    }

    public function ajax_start(): void {
        if ( ! check_ajax_referer( 'npe_mail_run', 'nonce', false ) ) {
            wp_send_json_error( array( 'message' => 'Недействительный nonce. Обновите страницу и попробуйте снова.' ), 403 );
        }

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => 'Недостаточно прав.' ), 403 );
        }

        $recipient_raw = isset( $_POST['recipient'] ) ? trim( (string) wp_unslash( $_POST['recipient'] ) ) : '';

        if ( '' === $recipient_raw ) {
            wp_send_json_error( array( 'message' => 'Поле Email обязательно для заполнения.' ), 400 );
        }

        $recipient = sanitize_email( $recipient_raw );

        if ( ! is_email( $recipient ) ) {
            wp_send_json_error( array( 'message' => 'Укажите корректный email для тестового письма.' ), 400 );
        }

        $selector = isset( $_POST['dkim_selector'] ) ? sanitize_text_field( wp_unslash( $_POST['dkim_selector'] ) ) : '';
        $user_id  = get_current_user_id();
        $token    = wp_generate_password( 32, false, false );

        $job = array(
            'token'         => $token,
            'user_id'       => $user_id,
            'recipient'     => $recipient,
            'dkim_selector' => $selector,
            'results'       => array(),
            'started'       => time(),
        );

        set_transient( self::job_key( $user_id ), $job, self::JOB_TTL );

        wp_send_json_success(
            array(
                'token'  => $token,
                'steps'  => Worker::steps(),
                'labels' => Worker::step_labels(),
            )
        );
    }

    public function ajax_step(): void {
        if ( ! check_ajax_referer( 'npe_mail_run', 'nonce', false ) ) {
            wp_send_json_error( array( 'message' => 'Недействительный nonce. Обновите страницу и попробуйте снова.' ), 403 );
        }

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => 'Недостаточно прав.' ), 403 );
        }

        $token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
        $step  = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : '';
        $steps = Worker::steps();

        if ( ! in_array( $step, $steps, true ) ) {
            wp_send_json_error( array( 'message' => 'Неизвестный шаг проверки.' ), 400 );
        }

        $user_id = get_current_user_id();
        $job     = get_transient( self::job_key( $user_id ) );

        if ( ! is_array( $job ) || empty( $job['token'] ) || ! hash_equals( (string) $job['token'], $token ) ) {
            wp_send_json_error( array( 'message' => 'Сессия проверки истекла. Запустите проверку заново.' ), 409 );
        }

        if ( isset( $job['results'][ $step ] ) ) {
            wp_send_json_error( array( 'message' => 'Шаг уже выполнен.' ), 409 );
        }

        $result                    = Worker::run_step( $step, $job );
        $job['results'][ $step ]   = $result;
        $remaining                 = array_values( array_diff( $steps, array_keys( $job['results'] ) ) );
        $done                      = array() === $remaining;

        if ( $done ) {
            $report = Worker::build_report( $job );
            delete_transient( self::job_key( $user_id ) );

            wp_send_json_success(
                array(
                    'done'        => true,
                    'step'        => $step,
                    'summary'     => Worker::step_summary( $step, $result ),
                    'report_time' => $report['time'],
                )
            );
        }

        set_transient( self::job_key( $user_id ), $job, self::JOB_TTL );

        wp_send_json_success(
            array(
                'done'    => false,
                'step'    => $step,
                'summary' => Worker::step_summary( $step, $result ),
                'next'    => $remaining[0],
            )
        );
    }

    /**
     * @param int $user_id
     */
    private static function job_key( int $user_id ): string {
        return 'npe_mail_job_' . $user_id;
    }
}
