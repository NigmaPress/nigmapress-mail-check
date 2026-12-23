<?php
/**
 * Анализ форм Contact Form 7 без отправки писем.
 *
 * @package NigmaPress\MailCheck
 */

namespace NigmaPress\MailCheck;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Cf7 {

    /**
     * @return array<string, mixed>
     */
    public static function analyze(): array {
        if ( ! class_exists( 'WPCF7_ContactForm' ) ) {
            return array(
                'active'  => false,
                'version' => '',
                'forms'   => array(),
                'checks'  => array(
                    Diagnostics::check(
                        'cf7_active',
                        'cf7',
                        'Contact Form 7',
                        'info',
                        'Contact Form 7 не активен — глубокая проверка форм CF7 пропущена. Общая часть (SMTP/PHPMailer, DNS и тестовая отправка через wp_mail) работает и для других форм.'
                    ),
                ),
            );
        }

        $version = defined( 'WPCF7_VERSION' ) ? (string) WPCF7_VERSION : '';
        $forms   = \WPCF7_ContactForm::find();

        if ( array() === $forms ) {
            return array(
                'active'  => true,
                'version' => $version,
                'forms'   => array(),
                'checks'  => array(
                    Diagnostics::check(
                        'cf7_forms',
                        'cf7',
                        'Contact Form 7',
                        'info',
                        'Contact Form 7 активен, но формы не найдены.'
                    ),
                ),
            );
        }

        $rows        = array();
        $with_issues = 0;
        $worst       = 'ok';

        foreach ( $forms as $form ) {
            $row    = self::analyze_form( $form );
            $rows[] = $row;

            if ( in_array( $row['status'], array( 'warning', 'error' ), true ) ) {
                $with_issues++;
            }

            if ( 'error' === $row['status'] ) {
                $worst = 'error';
            } elseif ( 'warning' === $row['status'] && 'ok' === $worst ) {
                $worst = 'warning';
            }
        }

        $details = array();

        if ( '' !== $version ) {
            $details[] = 'Версия Contact Form 7: ' . $version;
        }

        foreach ( $rows as $row ) {
            if ( array() === $row['notes'] ) {
                continue;
            }

            $notes_text = array_map(
                static function ( $note ) {
                    return (string) ( $note['text'] ?? '' );
                },
                $row['notes']
            );

            $details[] = sprintf(
                'Форма #%d «%s»: %s',
                (int) $row['id'],
                (string) $row['title'],
                implode( ' ', $notes_text )
            );
        }

        return array(
            'active'  => true,
            'version' => $version,
            'forms'   => $rows,
            'checks'  => array(
                Diagnostics::check(
                    'cf7_forms',
                    'cf7',
                    'Contact Form 7',
                    $worst,
                    sprintf(
                        'Проверено форм: %d; с замечаниями: %d.',
                        count( $rows ),
                        $with_issues
                    ),
                    $details
                ),
            ),
        );
    }

    /**
     * @param object $form WPCF7_ContactForm.
     * @return array<string, mixed>
     */
    private static function analyze_form( $form ): array {
        $id       = (int) $form->id();
        $title    = (string) $form->title();
        $props    = (array) $form->get_properties();
        $mail     = isset( $props['mail'] ) && is_array( $props['mail'] ) ? $props['mail'] : array();
        $mail_2   = isset( $props['mail_2'] ) && is_array( $props['mail_2'] ) ? $props['mail_2'] : array();
        $extra    = (string) ( $props['additional_settings'] ?? '' );
        $raw_form = method_exists( $form, 'prop' ) ? (string) $form->prop( 'form' ) : (string) ( $props['form'] ?? '' );
        $fields   = self::form_field_names( $raw_form );

        $notes = array();

        $mail_active    = ! empty( $mail['active'] );
        $mail2_active   = ! empty( $mail_2['active'] );
        $recipient      = (string) ( $mail['recipient'] ?? '' );
        $mail2_recipient = (string) ( $mail_2['recipient'] ?? '' );

        if ( ! $mail_active ) {
            $notes[] = self::note( 'warning', 'Основное письмо Mail отключено — форма не будет отправлять уведомление.' );
        }

        if ( '' === trim( $recipient ) ) {
            $notes[] = self::note( 'warning', 'Не указан получатель в Mail.' );
        } else {
            $recipient_tags = self::used_tags( $recipient );
            $field_tags     = array_values( array_diff( $recipient_tags, self::special_tags( $recipient_tags ) ) );

            foreach ( $field_tags as $tag_name ) {
                $notes[] = self::note(
                    'warning',
                    sprintf(
                        'Получатель содержит тег [%s] — письмо может уйти посетителю, а не администратору.',
                        $tag_name
                    )
                );
            }
        }

        $mail_texts = array(
            'recipient'          => $recipient,
            'sender'             => (string) ( $mail['sender'] ?? '' ),
            'subject'            => (string) ( $mail['subject'] ?? '' ),
            'body'               => (string) ( $mail['body'] ?? '' ),
            'additional_headers' => (string) ( $mail['additional_headers'] ?? '' ),
        );

        if ( $mail2_active ) {
            $mail_texts['mail_2_recipient'] = $mail2_recipient;
            $mail_texts['mail_2_sender']    = (string) ( $mail_2['sender'] ?? '' );
            $mail_texts['mail_2_subject']   = (string) ( $mail_2['subject'] ?? '' );
            $mail_texts['mail_2_body']      = (string) ( $mail_2['body'] ?? '' );

            if ( '' === trim( $mail2_recipient ) ) {
                $notes[] = self::note( 'warning', 'Включён Mail (2), но не указан получатель.' );
            }
        }

        $missing = array();

        foreach ( $mail_texts as $text ) {
            foreach ( self::used_tags( $text ) as $tag_name ) {
                if ( in_array( $tag_name, self::special_tags( array( $tag_name ) ), true ) ) {
                    continue;
                }

                if ( ! in_array( $tag_name, $fields, true ) ) {
                    $missing[ $tag_name ] = true;
                }
            }
        }

        if ( array() !== $missing ) {
            $notes[] = self::note(
                'ok',
                'В шаблонах писем используются теги, которых нет в форме: ' . implode( ', ', array_map( static function ( $name ) {
                    return '[' . $name . ']';
                }, array_keys( $missing ) ) ) . '.'
            );
        }

        if ( preg_match( '/skip_mail\s*:\s*(on|true|1|yes)/i', $extra ) ) {
            $notes[] = self::note( 'warning', 'Включён skip_mail — CF7 не будет отправлять письма.' );
        }

        if ( preg_match( '/demo_mode\s*:\s*(on|true|1|yes)/i', $extra ) ) {
            $notes[] = self::note( 'error', 'Включён demo_mode — отправка писем отключена.' );
        }

        $headers = (string) ( $mail['additional_headers'] ?? '' );
        if ( '' !== trim( $headers ) && false === stripos( $headers, 'reply-to:' ) ) {
            $notes[] = self::note( 'info', 'В additional_headers не задан Reply-To — ответы могут уходить на адрес отправителя.' );
        }

        $status = self::worst_status( $notes );

        return array(
            'id'            => $id,
            'title'         => $title,
            'mail_active'   => $mail_active,
            'recipient'     => $recipient,
            'sender'        => (string) ( $mail['sender'] ?? '' ),
            'mail2_active'  => $mail2_active,
            'mail2_recipient' => $mail2_recipient,
            'status'        => $status,
            'notes'         => $notes,
        );
    }

    /**
     * @param string $raw_form
     * @return list<string>
     */
    public static function form_field_names( string $raw_form ): array {
        $names = array();

        if ( class_exists( 'WPCF7_FormTagsManager' ) ) {
            try {
                $manager = \WPCF7_FormTagsManager::get_instance();
                $tags    = $manager->scan( $raw_form );

                foreach ( (array) $tags as $tag ) {
                    $name = isset( $tag->name ) ? (string) $tag->name : '';
                    if ( '' !== $name ) {
                        $names[] = $name;
                    }
                }
            } catch ( \Throwable $e ) {
                $names = array();
            }
        }

        if ( array() === $names ) {
            preg_match_all( '/\[(?:[a-zA-Z0-9_-]+)?\s*([a-zA-Z][a-zA-Z0-9_-]*)/', $raw_form, $matches );
            $names = $matches[1] ?? array();
        }

        return array_values( array_unique( $names ) );
    }

    /**
     * @param string $text
     * @return list<string>
     */
    public static function used_tags( string $text ): array {
        $tags = array();

        if ( preg_match_all( '/\[([a-zA-Z_][a-zA-Z0-9_-]*)\]/', $text, $matches ) ) {
            $tags = $matches[1];
        }

        return array_values( array_unique( $tags ) );
    }

    /**
     * @param list<string> $tags
     * @return list<string>
     */
    public static function special_tags( array $tags ): array {
        return array_values( array_filter( $tags, static function ( $tag ) {
            return '' !== $tag && '_' === $tag[0];
        } ) );
    }

    /**
     * @param list<array{status: string, text: string}> $notes
     * @return string
     */
    private static function worst_status( array $notes ): string {
        $rank = array( 'ok' => 0, 'info' => 1, 'warning' => 2, 'error' => 3 );
        $worst = 'ok';

        foreach ( $notes as $note ) {
            $status = (string) ( $note['status'] ?? 'info' );
            if ( ( $rank[ $status ] ?? 0 ) > ( $rank[ $worst ] ?? 0 ) ) {
                $worst = $status;
            }
        }

        return $worst;
    }

    /**
     * @param string $status
     * @param string $text
     * @return array{status: string, text: string}
     */
    private static function note( string $status, string $text ): array {
        return array(
            'status' => $status,
            'text'   => $text,
        );
    }
}
