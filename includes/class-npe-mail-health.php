<?php
/**
 * Необязательная интеграция с Health → Notice плагина nigmapress-events.
 *
 * Никаких проверок здесь не выполняется: используется только сохранённый
 * отчёт последнего ручного запуска.
 *
 * @package NigmaPress\MailCheck
 */

namespace NigmaPress\MailCheck;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Health_Integration {

    public function __construct() {
        add_filter( 'npe_health_checks', array( $this, 'register_health_checks' ) );
    }

    /**
     * @return bool
     */
    public static function parent_supports(): bool {
        if ( ! class_exists( '\NigmaPress\Events\Core\Health' )
            || ! method_exists( '\NigmaPress\Events\Core\Health', 'supports_external_checks' ) ) {
            return false;
        }

        try {
            return (bool) \NigmaPress\Events\Core\Health::supports_external_checks();
        } catch ( \Throwable $e ) {
            return false;
        }
    }

    /**
     * @param mixed $checks
     * @return array<int, mixed>
     */
    public function register_health_checks( $checks ): array {
        $checks = is_array( $checks ) ? $checks : array();

        if ( ! self::parent_supports() ) {
            return $checks;
        }

        $problem = self::problem();

        if ( null !== $problem ) {
            $checks[] = $problem;
        }

        return $checks;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function problem(): ?array {
        $report = Worker::last_report();
        $url    = admin_url( 'options-general.php?page=' . Admin::PAGE_SLUG );

        if ( null === $report ) {
            return array(
                'id'           => 'npe_mail_not_run',
                'severity'     => 'info',
                'message'      => 'Проверка почты и форм ещё не запускалась. Запустите её вручную кнопкой «Протестировать отправку форм».',
                'action_url'   => $url,
                'action_label' => 'Открыть проверку почты',
                'actions'      => array(
                    array(
                        'url'   => $url,
                        'label' => 'Открыть проверку почты',
                    ),
                ),
            );
        }

        $overall = (string) ( $report['overall'] ?? 'ok' );

        if ( 'error' !== $overall && 'warning' !== $overall ) {
            return null;
        }

        $counts = isset( $report['counts'] ) && is_array( $report['counts'] ) ? $report['counts'] : array();
        $errors = (int) ( $counts['error'] ?? 0 );
        $warns  = (int) ( $counts['warning'] ?? 0 );
        $when   = wp_date( 'd.m.Y H:i', (int) ( $report['time'] ?? time() ) );

        return array(
            'id'           => 'npe_mail_report',
            'severity'     => 'error' === $overall ? 'critical' : 'warning',
            'message'      => sprintf(
                'Последняя проверка почты и форм (%1$s): ошибок — %2$d, предупреждений — %3$d. Откройте отчёт, чтобы увидеть детали и выполнить повторную проверку.',
                $when,
                $errors,
                $warns
            ),
            'action_url'   => $url,
            'action_label' => 'Открыть отчёт',
            'actions'      => array(
                array(
                    'url'   => $url,
                    'label' => 'Открыть отчёт',
                ),
            ),
        );
    }
}
