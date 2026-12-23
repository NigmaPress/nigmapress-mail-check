<?php
/**
 * Тестовая отправка одного письма через wp_mail() с перехватом параметров PHPMailer и ошибок.
 *
 * @package NigmaPress\MailCheck
 */

namespace NigmaPress\MailCheck;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Sender {

    /**
     * @param string $recipient
     * @return array<string, mixed>
     */
    public static function send_test( string $recipient ): array {
        $host    = (string) wp_parse_url( home_url(), PHP_URL_HOST );
        $subject = sprintf( 'Тест отправки почты с сайта %s', '' !== $host ? $host : home_url() );
        $message = implode(
            "\n",
            array(
                'Это тестовое письмо NigmaPress Проверка почты.',
                'Если вы его видите, цепочка wp_mail() отработала без ошибок на уровне WordPress.',
                'Доставка во «Входящие» этим тестом не гарантируется.',
            )
        );

        $snapshot = self::empty_snapshot();
        $debug    = array();
        $error    = '';

        $failed_cb = static function ( $wp_error ) use ( &$error ) {
            if ( $wp_error instanceof \WP_Error ) {
                $message = (string) $wp_error->get_error_message();
                if ( '' !== $message ) {
                    $error = $message;
                }
            } elseif ( is_string( $wp_error ) && '' !== $wp_error ) {
                $error = $wp_error;
            }
        };

        $init_cb = static function ( $phpmailer ) use ( &$snapshot, &$debug ) {
            if ( ! is_object( $phpmailer ) ) {
                return;
            }

            $snapshot = self::snapshot( $phpmailer );

            if ( isset( $phpmailer->Mailer ) && 'smtp' === strtolower( (string) $phpmailer->Mailer ) ) {
                $phpmailer->SMTPDebug = 2;
                $phpmailer->Debugoutput = static function ( $str, $level = 0 ) use ( &$debug ) {
                    $str = trim( (string) $str );
                    if ( '' === $str ) {
                        return;
                    }
                    $debug[] = $str;
                    if ( count( $debug ) > 250 ) {
                        array_shift( $debug );
                    }
                };
            }
        };

        add_action( 'wp_mail_failed', $failed_cb, 10, 1 );
        add_action( 'phpmailer_init', $init_cb, PHP_INT_MAX, 1 );

        try {
            $sent = (bool) wp_mail( $recipient, $subject, $message );
        } catch ( \Throwable $e ) {
            $sent = false;
            if ( '' === $error ) {
                $error = $e->getMessage();
            }
        } finally {
            remove_action( 'wp_mail_failed', $failed_cb, 10 );
            remove_action( 'phpmailer_init', $init_cb, PHP_INT_MAX );
        }

        if ( ! $sent && '' === $error ) {
            $error = 'wp_mail() вернул false без описания ошибки.';
        }

        $debug_text = implode( "\n", $debug );
        if ( strlen( $debug_text ) > 6000 ) {
            $debug_text = substr( $debug_text, -6000 );
        }

        if ( '' !== $error ) {
            $error = substr( $error, 0, 1000 );
        }

        return array(
            'recipient' => $recipient,
            'subject'   => $subject,
            'sent'      => $sent,
            'error'     => $error,
            'debug'     => $debug_text,
            'snapshot'  => $snapshot,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function empty_snapshot(): array {
        return array(
            'mailer'          => '',
            'host'            => '',
            'port'            => 0,
            'smtp_auth'       => false,
            'secure'          => '',
            'auto_tls'        => null,
            'username_set'    => false,
            'from'            => '',
            'from_name'       => '',
            'sender'          => '',
            'return_path'     => '',
            'timeout'         => 0,
            'dkim_domain'     => '',
            'dkim_selector'   => '',
            'dkim_private_set'=> false,
        );
    }

    /**
     * @param object $phpmailer
     * @return array<string, mixed>
     */
    private static function snapshot( $phpmailer ): array {
        $mailer = isset( $phpmailer->Mailer ) ? (string) $phpmailer->Mailer : '';
        $host   = isset( $phpmailer->Host ) ? (string) $phpmailer->Host : '';

        return array(
            'mailer'           => strtolower( $mailer ),
            'host'             => substr( trim( $host ), 0, 200 ),
            'port'             => isset( $phpmailer->Port ) ? (int) $phpmailer->Port : 0,
            'smtp_auth'        => ! empty( $phpmailer->SMTPAuth ),
            'secure'           => isset( $phpmailer->SMTPSecure ) ? (string) $phpmailer->SMTPSecure : '',
            'auto_tls'         => isset( $phpmailer->SMTPAutoTLS ) ? (bool) $phpmailer->SMTPAutoTLS : null,
            'username_set'     => ! empty( $phpmailer->Username ),
            'from'             => isset( $phpmailer->From ) ? substr( (string) $phpmailer->From, 0, 200 ) : '',
            'from_name'        => isset( $phpmailer->FromName ) ? substr( (string) $phpmailer->FromName, 0, 200 ) : '',
            'sender'           => isset( $phpmailer->Sender ) ? substr( (string) $phpmailer->Sender, 0, 200 ) : '',
            'return_path'      => isset( $phpmailer->ReturnPath ) ? substr( (string) $phpmailer->ReturnPath, 0, 200 ) : '',
            'timeout'          => isset( $phpmailer->Timeout ) ? (int) $phpmailer->Timeout : 0,
            'dkim_domain'      => isset( $phpmailer->DKIM_domain ) ? (string) $phpmailer->DKIM_domain : '',
            'dkim_selector'    => isset( $phpmailer->DKIM_selector ) ? (string) $phpmailer->DKIM_selector : '',
            'dkim_private_set' => ! empty( $phpmailer->DKIM_private ),
        );
    }
}
