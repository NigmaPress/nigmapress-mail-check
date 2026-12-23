<?php
/**
 * Проверка окружения WordPress: PHP mail(), перехват wp_mail(), SMTP-плагины и хуки.
 *
 * @package NigmaPress\MailCheck
 */

namespace NigmaPress\MailCheck;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Diagnostics {

    /**
     * Известные почтовые плагины: slug папки => человекочитаемое имя.
     */
    const KNOWN_SMTP = array(
        'wp-mail-smtp'                        => 'WP Mail SMTP',
        'wp-mail-smtp-pro'                    => 'WP Mail SMTP Pro',
        'easy-wp-smtp'                        => 'Easy WP SMTP',
        'easy-wp-smtp-pro'                    => 'Easy WP SMTP Pro',
        'post-smtp'                           => 'Post SMTP',
        'fluent-smtp'                         => 'FluentSMTP',
        'fluent-smtp-pro'                     => 'FluentSMTP Pro',
        'wp-offload-ses'                      => 'WP Offload SES',
        'amazon-ses-and-simple-email-sending' => 'Amazon SES',
        'sendgrid-email-delivery-simplified'  => 'SendGrid',
        'mailgun'                             => 'Mailgun',
        'wp-smtp'                             => 'WP SMTP',
        'mailersend'                          => 'MailerSend',
        'brevo'                               => 'Brevo',
        'sendinblue'                          => 'Sendinblue',
        'socketlabs'                          => 'SocketLabs',
    );

    /**
     * Плагины, которые перехватывают phpmailer_init, но не являются транспортом.
     */
    const NON_TRANSPORT_PLUGINS = array(
        'contact-form-7',
        'nigmapress-mail-check',
    );

    const HOOKS = array(
        'phpmailer_init',
        'pre_wp_mail',
        'wp_mail_failed',
        'wp_mail_from',
        'wp_mail_from_name',
    );

    /**
     * @return array<string, mixed>
     */
    public static function environment(): array {
        $hooks           = self::collect_hooks();
        $active_plugins  = self::active_plugins();
        $hook_plugins    = array();
        $other_hooks     = array();

        foreach ( $hooks as $hook => $callbacks ) {
            foreach ( $callbacks as $callback ) {
                $slug = (string) ( $callback['slug'] ?? '' );

                if ( '' === $slug || in_array( $slug, self::NON_TRANSPORT_PLUGINS, true ) ) {
                    continue;
                }

                if ( self::is_transport_slug( $slug ) ) {
                    $hook_plugins[ $slug ][ $hook ][] = $callback;
                } else {
                    $other_hooks[ $slug ][ $hook ][] = $callback;
                }
            }
        }

        $transport_slugs = array_keys( $hook_plugins );

        foreach ( $active_plugins as $slug ) {
            if ( self::is_transport_slug( $slug ) ) {
                $transport_slugs[] = $slug;
            }
        }

        $transport_slugs = array_values( array_unique( $transport_slugs ) );
        $rows            = array();
        $configs         = array();

        foreach ( $transport_slugs as $slug ) {
            $configs[ $slug ] = self::config_for( $slug );
            $rows[]           = array(
                'slug'      => $slug,
                'name'      => self::plugin_name( $slug ),
                'active'    => in_array( $slug, $active_plugins, true ),
                'transport' => true,
                'hooks'     => self::slugs_hooks( $slug, $hooks ),
                'config'    => $configs[ $slug ],
            );
        }

        foreach ( $other_hooks as $slug => $slug_hooks ) {
            $rows[] = array(
                'slug'      => $slug,
                'name'      => self::plugin_name( $slug ),
                'active'    => in_array( $slug, $active_plugins, true ),
                'transport' => false,
                'hooks'     => array_keys( $slug_hooks ),
                'config'    => array(
                    'status'  => 'info',
                    'label'   => 'не транспортный плагин',
                    'details' => array(),
                ),
            );
        }

        $php_mail       = self::php_mail_info();
        $wp_mail        = self::wp_mail_info();
        $phpmailer      = self::phpmailer_info();
        $smtp_transport = $transport_slugs;

        $checks = array();

        if ( ! $php_mail['exists'] || $php_mail['disabled'] ) {
            $checks[] = self::check(
                'php_mail',
                'environment',
                'PHP mail()',
                'error',
                ! $php_mail['exists']
                    ? 'Функция mail() недоступна в PHP.'
                    : 'Функция mail() отключена через disable_functions.',
                array( 'disable_functions: ' . ( $php_mail['disable_functions'] ?: '—' ) )
            );
        } elseif ( array() === $smtp_transport && '' === $php_mail['sendmail_path'] ) {
            $checks[] = self::check(
                'php_mail',
                'environment',
                'PHP mail()',
                'warning',
                'SMTP-плагин не обнаружен, а sendmail_path пуст — отправка через PHP mail() может не работать.',
                array( 'sendmail_path: —' )
            );
        } else {
            $checks[] = self::check(
                'php_mail',
                'environment',
                'PHP mail()',
                'ok',
                'Функция mail() доступна.',
                array( 'sendmail_path: ' . ( '' !== $php_mail['sendmail_path'] ? $php_mail['sendmail_path'] : '—' ) )
            );
        }

        if ( $wp_mail['overridden'] ) {
            $details = array( 'Файл: ' . $wp_mail['file'] );
            if ( '' !== $wp_mail['slug'] ) {
                $details[] = 'Плагин: ' . self::plugin_name( $wp_mail['slug'] );
            }
            $checks[] = self::check(
                'wp_mail_override',
                'environment',
                'Функция wp_mail()',
                'warning',
                'wp_mail() переопределена другим кодом — встроенная проверка WordPress может не отражать реальную отправку.',
                $details
            );
        } else {
            $checks[] = self::check(
                'wp_mail_override',
                'environment',
                'Функция wp_mail()',
                'ok',
                'Используется стандартная wp_mail() WordPress.'
            );
        }

        if ( $phpmailer['exists'] ) {
            $checks[] = self::check(
                'phpmailer',
                'environment',
                'PHPMailer',
                'ok',
                'Встроенный PHPMailer WordPress доступен' . ( '' !== $phpmailer['version'] ? ' (версия ' . $phpmailer['version'] . ')' : '' ) . '.'
            );
        } else {
            $checks[] = self::check(
                'phpmailer',
                'environment',
                'PHPMailer',
                'error',
                'Файл встроенного PHPMailer не найден — отправка через wp_mail() может быть нарушена.'
            );
        }

        if ( array() === $smtp_transport ) {
            $checks[] = self::check(
                'smtp_transport',
                'environment',
                'SMTP-плагин',
                'warning',
                'Активный SMTP-плагин не обнаружен — письма отправляются через PHP mail() или другой перехват wp_mail().',
                self::hook_details( $hook_plugins )
            );
        } elseif ( count( $smtp_transport ) > 1 ) {
            $names = array_map( array( __CLASS__, 'plugin_name' ), $smtp_transport );
            $checks[] = self::check(
                'smtp_transport',
                'environment',
                'SMTP-плагин',
                'error',
                'Обнаружено несколько почтовых транспортов: ' . implode( ', ', $names ) . '. Возможен конфликт хуков.',
                self::hook_details( $hook_plugins )
            );
        } else {
            $slug   = $smtp_transport[0];
            $config = $configs[ $slug ] ?? array();
            $status = (string) ( $config['status'] ?? 'warning' );
            $detail = $config['label'] ?? '';
            $checks[] = self::check(
                'smtp_transport',
                'environment',
                'SMTP-плагин',
                'error' === $status ? 'warning' : 'ok',
                'Обнаружен почтовый транспорт: ' . self::plugin_name( $slug ) . ( '' !== $detail ? ' — ' . $detail : '' ) . '.',
                array_merge(
                    self::hook_details( $hook_plugins ),
                    isset( $config['details'] ) && is_array( $config['details'] ) ? $config['details'] : array()
                )
            );
        }

        foreach ( $transport_slugs as $slug ) {
            $config = $configs[ $slug ] ?? array();
            if ( 'warning' === ( $config['status'] ?? '' ) || 'error' === ( $config['status'] ?? '' ) ) {
                $checks[] = self::check(
                    'smtp_config_' . sanitize_key( $slug ),
                    'environment',
                    'Настройки ' . self::plugin_name( $slug ),
                    'error' === $config['status'] ? 'error' : 'warning',
                    (string) ( $config['message'] ?? $config['label'] ?? 'Настройки почтового плагина требуют внимания.' ),
                    isset( $config['details'] ) && is_array( $config['details'] ) ? $config['details'] : array()
                );
            }
        }

        return array(
            'checks'     => $checks,
            'plugins'    => $rows,
            'php'        => $php_mail,
            'wp_mail'    => $wp_mail,
            'phpmailer'  => $phpmailer,
            'transport'  => $smtp_transport,
            'hooks'      => $hooks,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function php_mail_info(): array {
        $disabled_raw = (string) ini_get( 'disable_functions' );
        $disabled     = array_filter( array_map( 'trim', explode( ',', $disabled_raw ) ) );

        return array(
            'exists'           => function_exists( 'mail' ),
            'disabled'         => in_array( 'mail', $disabled, true ),
            'disable_functions'=> $disabled_raw,
            'sendmail_path'    => trim( (string) ini_get( 'sendmail_path' ) ),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function wp_mail_info(): array {
        $file = '';
        $slug = '';

        try {
            $reflection = new \ReflectionFunction( 'wp_mail' );
            $raw_file   = $reflection->getFileName();
            $file       = $raw_file ? wp_normalize_path( (string) $raw_file ) : '';
            $slug       = '' !== $file ? self::plugin_slug_from_path( $file ) : '';
        } catch ( \Throwable $e ) {
            return array(
                'overridden' => false,
                'file'       => '',
                'slug'       => '',
            );
        }

        return array(
            'overridden' => '' !== $file && false === strpos( $file, '/wp-includes/pluggable.php' ),
            'file'       => $file,
            'slug'       => $slug,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function phpmailer_info(): array {
        $file    = ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
        $class   = 'PHPMailer\\PHPMailer\\PHPMailer';
        $exists  = file_exists( $file ) || class_exists( $class );
        $version = '';

        if ( class_exists( $class ) && defined( $class . '::VERSION' ) ) {
            $version = (string) constant( $class . '::VERSION' );
        }

        return array(
            'exists'  => $exists,
            'file'    => $file,
            'version' => $version,
        );
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private static function collect_hooks(): array {
        global $wp_filter;

        $result = array();

        foreach ( self::HOOKS as $hook ) {
            $result[ $hook ] = array();

            if ( empty( $wp_filter[ $hook ] ) || empty( $wp_filter[ $hook ]->callbacks ) ) {
                continue;
            }

            foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
                foreach ( $callbacks as $callback_entry ) {
                    $callback = $callback_entry['function'] ?? null;
                    $info     = self::callback_info( $callback );
                    $info['priority'] = (int) $priority;
                    $info['name']     = self::callback_name( $callback );
                    $result[ $hook ][] = $info;
                }
            }
        }

        return $result;
    }

    /**
     * @param mixed $callback
     * @return array<string, mixed>
     */
    private static function callback_info( $callback ): array {
        try {
            if ( $callback instanceof \Closure ) {
                $reflection = new \ReflectionFunction( $callback );
            } elseif ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
                list( $class_name, $method_name ) = explode( '::', $callback, 2 );
                $reflection = new \ReflectionMethod( $class_name, $method_name );
            } elseif ( is_string( $callback ) ) {
                $reflection = new \ReflectionFunction( $callback );
            } elseif ( is_array( $callback ) && 2 === count( $callback ) ) {
                $reflection = new \ReflectionMethod( $callback[0], $callback[1] );
            } elseif ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
                $reflection = new \ReflectionMethod( $callback, '__invoke' );
            } else {
                return array( 'file' => '', 'slug' => '' );
            }

            $file = $reflection->getFileName() ? (string) $reflection->getFileName() : '';
            $file = '' !== $file ? wp_normalize_path( $file ) : '';

            return array(
                'file' => $file,
                'slug' => self::plugin_slug_from_path( $file ),
            );
        } catch ( \Throwable $e ) {
            return array( 'file' => '', 'slug' => '' );
        }
    }

    /**
     * @param mixed $callback
     */
    private static function callback_name( $callback ): string {
        if ( is_string( $callback ) ) {
            return $callback;
        }

        if ( is_array( $callback ) && isset( $callback[0], $callback[1] ) ) {
            $target = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
            return $target . '::' . (string) $callback[1];
        }

        if ( $callback instanceof \Closure ) {
            return 'Closure';
        }

        return is_object( $callback ) ? get_class( $callback ) : gettype( $callback );
    }

    /**
     * @param string $file
     */
    public static function plugin_slug_from_path( string $file ): string {
        $file = wp_normalize_path( $file );

        if ( preg_match( '#/wp-content/(?:plugins|mu-plugins)/([^/]+)#i', $file, $matches ) ) {
            return (string) preg_replace( '/\.php$/i', '', $matches[1] );
        }

        return '';
    }

    /**
     * @return list<string>
     */
    private static function active_plugins(): array {
        $files = (array) get_option( 'active_plugins', array() );

        if ( is_multisite() ) {
            $network = (array) get_site_option( 'active_sitewide_plugins', array() );
            $files   = array_merge( $files, array_keys( $network ) );
        }

        $slugs = array();

        foreach ( array_unique( $files ) as $plugin_file ) {
            $plugin_file = (string) $plugin_file;
            $dir         = dirname( $plugin_file );
            $slug        = ( '.' === $dir || '' === $dir ) ? basename( $plugin_file, '.php' ) : $dir;
            $slugs[]     = $slug;
        }

        return array_values( array_unique( $slugs ) );
    }

    /**
     * @param string $slug
     */
    private static function is_transport_slug( string $slug ): bool {
        if ( isset( self::KNOWN_SMTP[ $slug ] ) ) {
            return true;
        }

        return (bool) preg_match( '/(smtp|sendgrid|mailgun|postmark|sparkpost|mailjet|brevo|sendinblue|amazonses|amazon-ses|offload-ses|resend|mailersend)/i', $slug );
    }

    /**
     * @param string $slug
     */
    public static function plugin_name( string $slug ): string {
        if ( isset( self::KNOWN_SMTP[ $slug ] ) ) {
            return self::KNOWN_SMTP[ $slug ];
        }

        return '' !== $slug ? $slug : 'неизвестный плагин';
    }

    /**
     * @param string $slug
     * @param array<string, list<array<string, mixed>>> $hooks
     * @return list<string>
     */
    private static function slugs_hooks( string $slug, array $hooks ): array {
        $found = array();

        foreach ( $hooks as $hook => $callbacks ) {
            foreach ( $callbacks as $callback ) {
                if ( ( $callback['slug'] ?? '' ) === $slug ) {
                    $found[] = $hook;
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * @param array<string, mixed> $hook_plugins
     * @return list<string>
     */
    private static function hook_details( array $hook_plugins ): array {
        $details = array();

        foreach ( $hook_plugins as $slug => $slug_hooks ) {
            foreach ( $slug_hooks as $hook => $callbacks ) {
                foreach ( $callbacks as $callback ) {
                    $details[] = $hook . ': ' . ( $callback['name'] ?? 'callback' ) . ' (p=' . (int) ( $callback['priority'] ?? 0 ) . ', ' . self::plugin_name( $slug ) . ')';
                }
            }
        }

        return array_values( array_unique( $details ) );
    }

    /**
     * @param string $slug
     * @return array<string, mixed>
     */
    private static function config_for( string $slug ): array {
        if ( in_array( $slug, array( 'wp-mail-smtp', 'wp-mail-smtp-pro' ), true ) ) {
            return self::wp_mail_smtp_config();
        }

        return array(
            'status'  => 'info',
            'label'   => 'настройки не проверяются автоматически',
            'message' => 'Плагин ' . self::plugin_name( $slug ) . ' активен; проверьте его настройки вручную.',
            'details' => array(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function wp_mail_smtp_config(): array {
        $options = get_option( 'wp_mail_smtp' );

        if ( ! is_array( $options ) ) {
            return array(
                'status'  => 'error',
                'label'   => 'настройки не найдены',
                'message' => 'WP Mail SMTP активен, но опция wp_mail_smtp отсутствует.',
                'details' => array(),
            );
        }

        $mailer = (string) ( $options['mail']['mailer'] ?? '' );
        $smtp   = isset( $options['smtp'] ) && is_array( $options['smtp'] ) ? $options['smtp'] : array();
        $host   = trim( (string) ( $smtp['host'] ?? '' ) );
        $port   = (int) ( $smtp['port'] ?? 0 );
        $enc    = (string) ( $smtp['encryption'] ?? '' );
        $auth   = ! empty( $smtp['auth'] );
        $user   = ! empty( $smtp['user'] );
        $pass   = ! empty( $smtp['pass'] );

        if ( '' === $mailer ) {
            return array(
                'status'  => 'warning',
                'label'   => 'транспорт не выбран',
                'message' => 'WP Mail SMTP активен, но почтовый транспорт (mailer) не выбран.',
                'details' => array(),
            );
        }

        if ( 'smtp' !== $mailer ) {
            return array(
                'status'  => 'info',
                'label'   => 'транспорт: ' . $mailer,
                'message' => 'WP Mail SMTP использует транспорт ' . $mailer . '.',
                'details' => array(
                    'Почтовый транспорт: ' . $mailer,
                ),
            );
        }

        $configured = '' !== $host && $port > 0 && ( ! $auth || $user );
        $details    = array(
            'Хост: ' . ( '' !== $host ? $host : '—' ),
            'Порт: ' . ( $port > 0 ? $port : '—' ),
            'Шифрование: ' . ( '' !== $enc ? $enc : '—' ),
            'Авторизация: ' . ( $auth ? 'да' : 'нет' ),
            'Логин: ' . ( $user ? 'задан' : 'не задан' ),
            'Пароль: ' . ( $pass ? 'задан' : 'не задан' ),
        );

        return array(
            'status'  => $configured ? 'ok' : 'warning',
            'label'   => $configured ? 'SMTP настроен' : 'SMTP настроен не полностью',
            'message' => $configured
                ? 'WP Mail SMTP: SMTP настроен (' . $host . ':' . $port . ').'
                : 'WP Mail SMTP: SMTP настроен не полностью — проверьте хост, порт и авторизацию.',
            'details' => $details,
        );
    }

    /**
     * @param string $id
     * @param string $section
     * @param string $label
     * @param string $status
     * @param string $message
     * @param array<int, string> $details
     * @return array<string, mixed>
     */
    public static function check( string $id, string $section, string $label, string $status, string $message, array $details = array() ): array {
        return array(
            'id'      => $id,
            'section' => $section,
            'label'   => $label,
            'status'  => $status,
            'message' => $message,
            'details' => array_values( array_filter( array_map( 'strval', $details ) ) ),
        );
    }
}
