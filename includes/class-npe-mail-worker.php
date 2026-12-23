<?php
/**
 * Пошаговый worker ручной проверки. Запускается только по кнопке через AJAX.
 *
 * @package NigmaPress\MailCheck
 */

namespace NigmaPress\MailCheck;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Worker {

    const OPTION_REPORT = 'npe_mail_last_report';

    /**
     * @return list<string>
     */
    public static function steps(): array {
        return array( 'environment', 'cf7', 'send', 'dns' );
    }

    /**
     * @return array<string, string>
     */
    public static function step_labels(): array {
        return array(
            'environment' => 'Окружение WordPress и SMTP-плагины',
            'cf7'         => 'Формы Contact Form 7',
            'send'        => 'Тестовая отправка письма',
            'dns'         => 'DNS: MX, SPF, DMARC, DKIM, PTR',
        );
    }

    /**
     * @param string $step
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    public static function run_step( string $step, array $job ): array {
        try {
            if ( 'environment' === $step ) {
                return Diagnostics::environment();
            }

            if ( 'cf7' === $step ) {
                return Cf7::analyze();
            }

            if ( 'send' === $step ) {
                $recipient = (string) ( $job['recipient'] ?? '' );

                if ( ! is_email( $recipient ) ) {
                    throw new \RuntimeException( 'Некорректный email получателя.' );
                }

                $send = Sender::send_test( $recipient );

                return array(
                    'checks' => array( self::send_check( $send ) ),
                    'send'   => $send,
                );
            }

            if ( 'dns' === $step ) {
                return self::run_dns_step( $job );
            }

            throw new \RuntimeException( 'Неизвестный шаг проверки.' );
        } catch ( \Throwable $e ) {
            $section = 'cf7' === $step ? 'cf7' : ( 'dns' === $step ? 'dns' : 'environment' );
            $label   = self::step_labels()[ $step ] ?? $step;

            return array(
                'checks' => array(
                    Diagnostics::check(
                        'step_' . sanitize_key( $step ),
                        $section,
                        $label,
                        'error',
                        'Шаг завершился ошибкой: ' . $e->getMessage()
                    ),
                ),
            );
        }
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function run_dns_step( array $job ): array {
        $send     = isset( $job['results']['send']['send'] ) && is_array( $job['results']['send']['send'] ) ? $job['results']['send']['send'] : array();
        $snapshot = isset( $send['snapshot'] ) && is_array( $send['snapshot'] ) ? $send['snapshot'] : array();

        $from_email = (string) ( $snapshot['from'] ?? '' );
        if ( ! is_email( $from_email ) ) {
            $admin_email = (string) get_option( 'admin_email', '' );
            $filtered    = (string) apply_filters( 'wp_mail_from', $admin_email );
            $from_email  = is_email( $filtered ) ? $filtered : ( is_email( $admin_email ) ? $admin_email : '' );
        }

        $domain = '';
        if ( '' !== $from_email && false !== strpos( $from_email, '@' ) ) {
            $domain = substr( $from_email, strpos( $from_email, '@' ) + 1 );
        }
        if ( '' === $domain ) {
            $domain = (string) wp_parse_url( home_url(), PHP_URL_HOST );
        }

        $selector = trim( (string) ( $job['dkim_selector'] ?? '' ) );
        if ( '' === $selector ) {
            $selector = trim( (string) ( $snapshot['dkim_selector'] ?? '' ) );
        }

        $dkim_domain = trim( (string) ( $snapshot['dkim_domain'] ?? '' ) );
        $smtp_host   = 'smtp' === (string) ( $snapshot['mailer'] ?? '' ) ? trim( (string) ( $snapshot['host'] ?? '' ) ) : '';

        $result = Dns::analyze_domain( $domain, $selector, $dkim_domain, $smtp_host );
        $result['sender_email'] = $from_email;

        return $result;
    }

    /**
     * @param array<string, mixed> $send
     * @return array<string, mixed>
     */
    private static function send_check( array $send ): array {
        $snapshot = isset( $send['snapshot'] ) && is_array( $send['snapshot'] ) ? $send['snapshot'] : array();
        $details  = self::snapshot_details( $snapshot );
        $sent     = ! empty( $send['sent'] );
        $error    = (string) ( $send['error'] ?? '' );

        if ( $sent ) {
            return Diagnostics::check(
                'test_send',
                'send',
                'Тестовая отправка',
                'ok',
                'Тестовое письмо передано почтовой системе (wp_mail() вернул true). Доставка во «Входящие» этим тестом не гарантируется — проверьте ящик получателя.',
                $details
            );
        }

        return Diagnostics::check(
            'test_send',
            'send',
            'Тестовая отправка',
            'error',
            'Тестовое письмо не отправлено: ' . ( '' !== $error ? $error : 'неизвестная ошибка wp_mail().' ),
            $details
        );
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return list<string>
     */
    private static function snapshot_details( array $snapshot ): array {
        $details = array();

        $map = array(
            'mailer'        => 'PHPMailer Mailer',
            'host'          => 'SMTP-хост',
            'port'          => 'SMTP-порт',
            'secure'        => 'Шифрование',
            'from'          => 'From',
            'from_name'     => 'FromName',
            'sender'        => 'Sender',
            'return_path'   => 'ReturnPath',
            'dkim_selector' => 'DKIM-селектор',
            'dkim_domain'   => 'DKIM-домен',
        );

        foreach ( $map as $key => $label ) {
            $value = $snapshot[ $key ] ?? '';
            if ( '' !== (string) $value && 0 !== $value ) {
                $details[] = $label . ': ' . (string) $value;
            }
        }

        if ( ! empty( $snapshot['smtp_auth'] ) ) {
            $details[] = 'SMTP-авторизация: да; логин ' . ( ! empty( $snapshot['username_set'] ) ? 'задан' : 'не задан' );
        }

        if ( ! empty( $snapshot['dkim_private_set'] ) ) {
            $details[] = 'DKIM-подпись: приватный ключ задан';
        }

        return $details;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    public static function build_report( array $job ): array {
        $results = isset( $job['results'] ) && is_array( $job['results'] ) ? $job['results'] : array();
        $env     = isset( $results['environment'] ) && is_array( $results['environment'] ) ? $results['environment'] : array();
        $cf7     = isset( $results['cf7'] ) && is_array( $results['cf7'] ) ? $results['cf7'] : array();
        $send    = isset( $results['send'] ) && is_array( $results['send'] ) ? $results['send'] : array();
        $dns     = isset( $results['dns'] ) && is_array( $results['dns'] ) ? $results['dns'] : array();

        $checks = array();

        foreach ( array( $env['checks'] ?? array(), $cf7['checks'] ?? array(), $send['checks'] ?? array(), $dns['checks'] ?? array() ) as $group ) {
            foreach ( (array) $group as $check ) {
                if ( is_array( $check ) && isset( $check['status'], $check['message'] ) ) {
                    $checks[] = $check;
                }
            }
        }

        $counts = array(
            'ok'      => 0,
            'info'    => 0,
            'warning' => 0,
            'error'   => 0,
        );

        $overall = 'ok';

        foreach ( $checks as $check ) {
            $status = (string) $check['status'];
            if ( isset( $counts[ $status ] ) ) {
                $counts[ $status ]++;
            }
            if ( 'error' === $status ) {
                $overall = 'error';
            } elseif ( 'warning' === $status && 'ok' === $overall ) {
                $overall = 'warning';
            }
        }

        $report_dkim_selector = '';

        if ( isset( $dns['dkim'] ) && is_array( $dns['dkim'] ) && isset( $dns['dkim']['selector'] ) && '' !== (string) $dns['dkim']['selector'] ) {
            $report_dkim_selector = (string) $dns['dkim']['selector'];
        } elseif ( isset( $job['dkim_selector'] ) ) {
            $report_dkim_selector = (string) $job['dkim_selector'];
        }

        $report = array(
            'time'      => time(),
            'recipient' => (string) ( $job['recipient'] ?? '' ),
            'user_id'   => (int) ( $job['user_id'] ?? get_current_user_id() ),
            'overall'   => $overall,
            'counts'    => $counts,
            'checks'    => $checks,
            'plugins'   => isset( $env['plugins'] ) && is_array( $env['plugins'] ) ? $env['plugins'] : array(),
            'php'       => isset( $env['php'] ) && is_array( $env['php'] ) ? $env['php'] : array(),
            'wp_mail'   => isset( $env['wp_mail'] ) && is_array( $env['wp_mail'] ) ? $env['wp_mail'] : array(),
            'phpmailer' => isset( $env['phpmailer'] ) && is_array( $env['phpmailer'] ) ? $env['phpmailer'] : array(),
            'cf7'       => array(
                'active'  => ! empty( $cf7['active'] ),
                'version' => (string) ( $cf7['version'] ?? '' ),
            ),
            'forms'     => isset( $cf7['forms'] ) && is_array( $cf7['forms'] ) ? $cf7['forms'] : array(),
            'send'      => isset( $send['send'] ) && is_array( $send['send'] ) ? $send['send'] : array(),
            'dns'       => array_diff_key(
                $dns,
                array_flip( array( 'checks' ) )
            ),
            'dkim_selector' => trim( $report_dkim_selector ),
        );

        update_option( self::OPTION_REPORT, $report, false );

        return $report;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function last_report(): ?array {
        $report = get_option( self::OPTION_REPORT, null );

        if ( ! is_array( $report ) || ! isset( $report['time'], $report['checks'] ) ) {
            return null;
        }

        return $report;
    }

    /**
     * @param string $step
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    public static function step_summary( string $step, array $result ): array {
        $checks  = isset( $result['checks'] ) && is_array( $result['checks'] ) ? $result['checks'] : array();
        $counts  = array( 'ok' => 0, 'info' => 0, 'warning' => 0, 'error' => 0 );
        $overall = 'ok';

        foreach ( $checks as $check ) {
            $status = (string) ( $check['status'] ?? 'info' );
            if ( isset( $counts[ $status ] ) ) {
                $counts[ $status ]++;
            }
            if ( 'error' === $status ) {
                $overall = 'error';
            } elseif ( 'warning' === $status && 'ok' === $overall ) {
                $overall = 'warning';
            }
        }

        return array(
            'step'    => $step,
            'label'   => self::step_labels()[ $step ] ?? $step,
            'status'  => $overall,
            'counts'  => $counts,
            'checks'  => count( $checks ),
        );
    }
}
