<?php
/**
 * DNS-проверки через DoH (DNS over HTTPS) с кэшем в transient.
 *
 * Локальный dns_get_record() не используется по умолчанию: на отсутствующих
 * записях он может блокировать запрос на 10+ секунд. Его можно включить
 * фильтром npe_mail_allow_local_dns как аварийный fallback.
 *
 * @package NigmaPress\MailCheck
 */

namespace NigmaPress\MailCheck;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Dns {

    const DEFAULT_DOH = 'https://cloudflare-dns.com/dns-query';

    /**
     * @param string $domain
     * @param string $selector
     * @param string $dkim_domain
     * @param string $smtp_host
     * @return array<string, mixed>
     */
    public static function analyze_domain( string $domain, string $selector = '', string $dkim_domain = '', string $smtp_host = '' ): array {
        $domain = strtolower( trim( $domain ) );
        $domain = rtrim( $domain, '.' );

        if ( '' === $domain || ! preg_match( '/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/i', $domain ) ) {
            $check = Diagnostics::check(
                'dns_domain',
                'dns',
                'Домен отправителя',
                'error',
                'Не удалось определить корректный домен отправителя для DNS-проверки.'
            );

            return array(
                'domain' => $domain,
                'checks' => array( $check ),
                'mx'     => array( 'status' => 'error', 'message' => $check['message'], 'details' => array(), 'records' => array() ),
                'spf'    => array( 'status' => 'info', 'message' => 'Проверка не выполнялась.', 'details' => array(), 'records' => array() ),
                'dmarc'  => array( 'status' => 'info', 'message' => 'Проверка не выполнялась.', 'details' => array(), 'records' => array() ),
                'dkim'   => array( 'status' => 'info', 'message' => 'Проверка не выполнялась.', 'details' => array(), 'selector' => $selector, 'domain' => $domain, 'records' => array() ),
                'ptr'    => array( 'status' => 'info', 'message' => 'Проверка не выполнялась.', 'details' => array(), 'records' => array() ),
            );
        }

        $mx    = self::check_mx( $domain );
        $spf   = self::check_spf( $domain );
        $dmarc = self::check_dmarc( $domain );
        $dkim  = self::check_dkim( $domain, trim( $selector ), trim( $dkim_domain ) );
        $ptr   = self::check_ptr( trim( $smtp_host ) );

        $checks = array(
            Diagnostics::check( 'dns_mx', 'dns', 'MX-записи', $mx['status'], $mx['message'], $mx['details'] ),
            Diagnostics::check( 'dns_spf', 'dns', 'SPF', $spf['status'], $spf['message'], $spf['details'] ),
            Diagnostics::check( 'dns_dmarc', 'dns', 'DMARC', $dmarc['status'], $dmarc['message'], $dmarc['details'] ),
            Diagnostics::check( 'dns_dkim', 'dns', 'DKIM', $dkim['status'], $dkim['message'], $dkim['details'] ),
            Diagnostics::check( 'dns_ptr', 'dns', 'PTR / FCrDNS', $ptr['status'], $ptr['message'], $ptr['details'] ),
        );

        return array(
            'domain' => $domain,
            'checks' => $checks,
            'mx'     => $mx,
            'spf'    => $spf,
            'dmarc'  => $dmarc,
            'dkim'   => $dkim,
            'ptr'    => $ptr,
        );
    }

    /**
     * DoH-запрос с кэшем.
     *
     * @param string $name
     * @param string $type
     * @return array<string, mixed>
     */
    public static function query( string $name, string $type ): array {
        $name = strtolower( rtrim( trim( $name ), '.' ) );
        $type = strtoupper( trim( $type ) );

        if ( '' === $name || ! in_array( $type, array( 'A', 'AAAA', 'MX', 'TXT', 'PTR', 'CNAME' ), true ) ) {
            return self::error_result( 'Некорректный DNS-запрос.' );
        }

        $cache_key = 'npe_mail_doh_' . md5( $type . '|' . $name );
        $cached    = get_transient( $cache_key );

        if ( is_array( $cached ) && isset( $cached['ok'] ) ) {
            return $cached;
        }

        $endpoint = (string) apply_filters( 'npe_mail_doh_endpoint', self::DEFAULT_DOH );
        $url      = add_query_arg(
            array(
                'name' => $name,
                'type' => $type,
            ),
            $endpoint
        );

        $timeout = (float) apply_filters( 'npe_mail_doh_timeout', 4 );
        $timeout = max( 1.0, min( 10.0, $timeout ) );
        $started = microtime( true );

        $response = wp_remote_get(
            $url,
            array(
                'timeout' => $timeout,
                'headers' => array( 'Accept' => 'application/dns-json' ),
            )
        );

        $elapsed = round( microtime( true ) - $started, 2 );

        if ( is_wp_error( $response ) ) {
            $result = self::error_result( 'DoH недоступен: ' . $response->get_error_message(), $elapsed );
            $result = self::maybe_local_fallback( $name, $type, $result );
            set_transient( $cache_key, $result, 300 );
            return $result;
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $body = (string) wp_remote_retrieve_body( $response );
        $json = json_decode( $body, true );

        if ( 200 !== $code || ! is_array( $json ) ) {
            $result = self::error_result( 'DoH вернул некорректный ответ (HTTP ' . $code . ').', $elapsed );
            $result = self::maybe_local_fallback( $name, $type, $result );
            set_transient( $cache_key, $result, 300 );
            return $result;
        }

        $status  = isset( $json['Status'] ) ? (int) $json['Status'] : -1;
        $answers = array();

        foreach ( (array) ( $json['Answer'] ?? array() ) as $answer ) {
            if ( ! is_array( $answer ) ) {
                continue;
            }

            $answers[] = array(
                'name' => (string) ( $answer['name'] ?? '' ),
                'type' => (int) ( $answer['type'] ?? 0 ),
                'ttl'  => (int) ( $answer['ttl'] ?? 0 ),
                'data' => (string) ( $answer['data'] ?? '' ),
            );
        }

        if ( 0 !== $status && 3 !== $status ) {
            $result = self::error_result( 'DNS-сервер вернул код ошибки ' . $status . '.', $elapsed );
            $result['answers'] = $answers;
            $result = self::maybe_local_fallback( $name, $type, $result );
            set_transient( $cache_key, $result, 300 );
            return $result;
        }

        $result = array(
            'ok'       => true,
            'nxdomain' => 3 === $status,
            'status'   => $status,
            'answers'  => $answers,
            'error'    => '',
            'time'     => $elapsed,
        );

        $ttl = (int) apply_filters( 'npe_mail_doh_cache_ttl', 6 * HOUR_IN_SECONDS );
        set_transient( $cache_key, $result, max( 60, $ttl ) );

        return $result;
    }

    /**
     * Разбор TXT-значения DoH: снимает кавычки и склеивает фрагменты.
     *
     * @param string $raw
     */
    public static function txt_decode( string $raw ): string {
        $raw = trim( $raw );

        if ( '' === $raw || '"' !== $raw[0] ) {
            return $raw;
        }

        $out = '';
        $len = strlen( $raw );
        $i   = 0;

        while ( $i < $len ) {
            while ( $i < $len && ctype_space( $raw[ $i ] ) ) {
                $i++;
            }

            if ( $i >= $len ) {
                break;
            }

            if ( '"' !== $raw[ $i ] ) {
                $out .= substr( $raw, $i );
                break;
            }

            $i++;

            while ( $i < $len ) {
                $char = $raw[ $i ];

                if ( '\\' === $char && $i + 1 < $len ) {
                    $out .= $raw[ $i + 1 ];
                    $i   += 2;
                    continue;
                }

                if ( '"' === $char ) {
                    $i++;
                    break;
                }

                $out .= $char;
                $i++;
            }
        }

        return $out;
    }

    /**
     * @param array<int, string> $txt_records
     * @return array<string, mixed>
     */
    public static function analyze_spf( array $txt_records ): array {
        $spf = array();

        foreach ( $txt_records as $record ) {
            $record = trim( (string) $record );
            if ( preg_match( '/^v=spf1(?:\s|$)/i', $record ) ) {
                $spf[] = $record;
            }
        }

        if ( array() === $spf ) {
            return array(
                'status'  => 'warning',
                'message' => 'SPF-запись не найдена — почтовые серверы не знают, какие серверы могут отправлять письма от домена.',
                'details' => array(),
                'records' => array(),
            );
        }

        if ( count( $spf ) > 1 ) {
            return array(
                'status'  => 'error',
                'message' => sprintf( 'Найдено несколько SPF-записей (%d) — это ошибка конфигурации, нужна ровно одна.', count( $spf ) ),
                'details' => $spf,
                'records' => $spf,
            );
        }

        $record  = $spf[0];
        $tokens  = (array) preg_split( '/\s+/', trim( $record ) );
        $lookups = 0;
        $all     = null;

        foreach ( $tokens as $index => $token ) {
            if ( 0 === $index ) {
                continue;
            }

            $lower = strtolower( $token );

            if ( preg_match( '/^[+\-~?]?all$/', $lower ) ) {
                $all = $lower;
                continue;
            }

            if ( preg_match( '/^(include:|a(?::|$)|mx(?::|$)|ptr(?::|$)|exists:|redirect=)/', $lower ) ) {
                $lookups++;
            }
        }

        $details = array( 'Запись: ' . $record, 'DNS-lookup механизмов: ' . $lookups . ' из 10' );
        $status  = 'ok';
        $message = 'SPF-запись найдена.';

        if ( null === $all ) {
            $status  = 'warning';
            $message = 'SPF-запись есть, но не содержит механизма all.';
        } elseif ( in_array( $all, array( 'all', '+all' ), true ) ) {
            $status  = 'error';
            $message = 'SPF разрешает отправку всем (+all) — письма от домена можно подделывать.';
        } elseif ( '?all' === $all ) {
            $status  = 'warning';
            $message = 'SPF в режиме ?all (нейтральный) — серверы не отклоняют поддельные письма.';
        } elseif ( '~all' === $all ) {
            $message = 'SPF настроен (~all, softfail).';
        } elseif ( '-all' === $all ) {
            $message = 'SPF настроен (-all, fail).';
        }

        if ( $lookups > 10 ) {
            $status = 'error' === $status ? $status : 'warning';
            $message .= ' Превышен лимит 10 DNS-lookup механизмов — часть проверок может не выполняться.';
        }

        return array(
            'status'  => $status,
            'message' => $message,
            'details' => $details,
            'records' => $spf,
        );
    }

    /**
     * @param array<int, string> $txt_records
     * @return array<string, mixed>
     */
    public static function analyze_dmarc( array $txt_records ): array {
        $dmarc = array();

        foreach ( $txt_records as $record ) {
            $record = trim( (string) $record );
            if ( preg_match( '/^v=DMARC1\s*(?:;|$)/i', $record ) ) {
                $dmarc[] = $record;
            }
        }

        if ( array() === $dmarc ) {
            return array(
                'status'  => 'warning',
                'message' => 'DMARC-запись не найдена — нет политики для писем, не прошедших SPF/DKIM.',
                'details' => array(),
                'records' => array(),
            );
        }

        if ( count( $dmarc ) > 1 ) {
            return array(
                'status'  => 'warning',
                'message' => sprintf( 'Найдено несколько DMARC-записей (%d) — нужна ровно одна.', count( $dmarc ) ),
                'details' => $dmarc,
                'records' => $dmarc,
            );
        }

        $record = $dmarc[0];
        $tags   = array();

        foreach ( explode( ';', $record ) as $part ) {
            $part = trim( $part );
            if ( '' === $part || false === strpos( $part, '=' ) ) {
                continue;
            }
            list( $key, $value ) = explode( '=', $part, 2 );
            $tags[ strtolower( trim( $key ) ) ] = trim( $value );
        }

        $policy  = strtolower( (string) ( $tags['p'] ?? '' ) );
        $details = array( 'Запись: ' . $record );

        foreach ( array( 'p', 'sp', 'pct', 'rua', 'adkim', 'aspf' ) as $tag ) {
            if ( isset( $tags[ $tag ] ) && '' !== $tags[ $tag ] ) {
                $details[] = $tag . '=' . $tags[ $tag ];
            }
        }

        if ( '' === $policy ) {
            return array(
                'status'  => 'warning',
                'message' => 'DMARC-запись найдена, но не содержит тега p (политики).',
                'details' => $details,
                'records' => $dmarc,
            );
        }

        if ( 'none' === $policy ) {
            return array(
                'status'  => 'warning',
                'message' => 'DMARC в режиме p=none — письма только мониторятся, нарушения не блокируются.',
                'details' => $details,
                'records' => $dmarc,
            );
        }

        if ( in_array( $policy, array( 'quarantine', 'reject' ), true ) ) {
            return array(
                'status'  => 'ok',
                'message' => 'DMARC настроен (p=' . $policy . ').',
                'details' => $details,
                'records' => $dmarc,
            );
        }

        return array(
            'status'  => 'warning',
            'message' => 'DMARC содержит неизвестную политику p=' . $policy . '.',
            'details' => $details,
            'records' => $dmarc,
        );
    }

    /**
     * @param array<int, string> $txt_records
     * @param string $selector
     * @param string $domain
     * @return array<string, mixed>
     */
    public static function analyze_dkim( array $txt_records, string $selector, string $domain ): array {
        $records = array_values( array_filter( array_map( 'trim', $txt_records ) ) );

        if ( array() === $records ) {
            return array(
                'status'  => 'warning',
                'message' => sprintf( 'DKIM-запись не найдена: %s._domainkey.%s', $selector, $domain ),
                'details' => array(),
                'records' => array(),
            );
        }

        $record = implode( ' ', $records );

        if ( preg_match( '/p\s*=\s*(?:;|$)/i', $record ) ) {
            return array(
                'status'  => 'warning',
                'message' => 'DKIM-ключ пустой или отозван (p=).',
                'details' => array( 'Запись: ' . self::truncate( $record, 400 ) ),
                'records' => $records,
            );
        }

        if ( false === stripos( $record, 'v=DKIM1' ) ) {
            return array(
                'status'  => 'warning',
                'message' => 'DKIM-запись найдена, но не содержит v=DKIM1.',
                'details' => array( 'Запись: ' . self::truncate( $record, 400 ) ),
                'records' => $records,
            );
        }

        return array(
            'status'  => 'ok',
            'message' => sprintf( 'DKIM-запись найдена (селектор %s).', $selector ),
            'details' => array( 'Запись: ' . self::truncate( $record, 400 ) ),
            'records' => $records,
        );
    }

    /**
     * @param string $domain
     * @return array<string, mixed>
     */
    private static function check_mx( string $domain ): array {
        $result = self::query( $domain, 'MX' );

        if ( ! $result['ok'] ) {
            return array(
                'status'  => 'warning',
                'message' => 'Не удалось проверить MX через DoH: ' . $result['error'],
                'details' => array(),
                'records' => array(),
            );
        }

        $records = array();

        foreach ( $result['answers'] as $answer ) {
            if ( 15 !== (int) $answer['type'] ) {
                continue;
            }

            if ( preg_match( '/^(\d+)\s+(.+)$/', trim( $answer['data'] ), $matches ) ) {
                $records[] = array(
                    'priority' => (int) $matches[1],
                    'host'     => rtrim( $matches[2], '.' ),
                );
            }
        }

        usort( $records, static function ( $a, $b ) {
            return $a['priority'] <=> $b['priority'];
        } );

        if ( array() === $records ) {
            return array(
                'status'  => 'warning',
                'message' => 'MX-записи для домена ' . $domain . ' не найдены — почта на этот домен не принимается.',
                'details' => array(),
                'records' => array(),
            );
        }

        $details = array();
        $hosts   = array();

        foreach ( $records as $record ) {
            $details[] = $record['priority'] . ' ' . $record['host'];
            $hosts[]   = $record['host'];
        }

        return array(
            'status'  => 'ok',
            'message' => 'MX-записи найдены: ' . implode( ', ', $hosts ) . '.',
            'details' => $details,
            'records' => $records,
        );
    }

    /**
     * @param string $domain
     * @return array<string, mixed>
     */
    private static function check_spf( string $domain ): array {
        $result = self::query( $domain, 'TXT' );

        if ( ! $result['ok'] ) {
            return array(
                'status'  => 'warning',
                'message' => 'Не удалось проверить SPF через DoH: ' . $result['error'],
                'details' => array(),
                'records' => array(),
            );
        }

        return self::analyze_spf( self::extract_txt( $result['answers'] ) );
    }

    /**
     * @param string $domain
     * @return array<string, mixed>
     */
    private static function check_dmarc( string $domain ): array {
        $result = self::query( '_dmarc.' . $domain, 'TXT' );

        if ( ! $result['ok'] ) {
            return array(
                'status'  => 'warning',
                'message' => 'Не удалось проверить DMARC через DoH: ' . $result['error'],
                'details' => array(),
                'records' => array(),
            );
        }

        return self::analyze_dmarc( self::extract_txt( $result['answers'] ) );
    }

    /**
     * @param string $domain
     * @param string $selector
     * @param string $dkim_domain
     * @return array<string, mixed>
     */
    private static function check_dkim( string $domain, string $selector, string $dkim_domain ): array {
        $target_domain = '' !== $dkim_domain ? strtolower( rtrim( $dkim_domain, '.' ) ) : $domain;

        if ( '' === $selector ) {
            return array(
                'status'   => 'info',
                'message'  => 'DKIM-селектор не указан — проверка DKIM пропущена. Укажите селектор на странице или он определится после тестовой отправки, если SMTP-плагин задаёт DKIM.',
                'details'  => array(),
                'records'  => array(),
                'selector' => '',
                'domain'   => $target_domain,
            );
        }

        if ( ! preg_match( '/^[a-zA-Z0-9._-]+$/', $selector ) || ! preg_match( '/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/i', $target_domain ) ) {
            return array(
                'status'   => 'warning',
                'message'  => 'Некорректный селектор или домен DKIM.',
                'details'  => array(),
                'records'  => array(),
                'selector' => $selector,
                'domain'   => $target_domain,
            );
        }

        $name   = $selector . '._domainkey.' . $target_domain;
        $result = self::query( $name, 'TXT' );

        if ( ! $result['ok'] ) {
            return array(
                'status'   => 'warning',
                'message'  => 'Не удалось проверить DKIM через DoH: ' . $result['error'],
                'details'  => array(),
                'records'  => array(),
                'selector' => $selector,
                'domain'   => $target_domain,
            );
        }

        $analysis           = self::analyze_dkim( self::extract_txt( $result['answers'] ), $selector, $target_domain );
        $analysis['selector'] = $selector;
        $analysis['domain']   = $target_domain;

        return $analysis;
    }

    /**
     * @param string $smtp_host
     * @return array<string, mixed>
     */
    private static function check_ptr( string $smtp_host ): array {
        $smtp_host = strtolower( rtrim( trim( $smtp_host ), '.' ) );

        if ( '' === $smtp_host ) {
            return array(
                'status'  => 'info',
                'message' => 'SMTP-хост не определён (тестовая отправка не дала SMTP-хост) — проверка PTR пропущена.',
                'details' => array(),
                'records' => array(),
            );
        }

        $is_ipv4 = (bool) filter_var( $smtp_host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 );
        $is_ipv6 = (bool) filter_var( $smtp_host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 );

        if ( $is_ipv6 ) {
            return array(
                'status'  => 'info',
                'message' => 'SMTP-хост задан IPv6-адресом — автоматическая проверка PTR для IPv6 пропущена.',
                'details' => array(),
                'records' => array(),
            );
        }

        $ip = '';

        if ( $is_ipv4 ) {
            $ip = $smtp_host;
        } else {
            $a = self::query( $smtp_host, 'A' );

            if ( $a['ok'] ) {
                foreach ( $a['answers'] as $answer ) {
                    if ( 1 === (int) $answer['type'] && filter_var( $answer['data'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
                        $ip = $answer['data'];
                        break;
                    }
                }
            }

            if ( '' === $ip ) {
                return array(
                    'status'  => 'warning',
                    'message' => 'Не удалось определить IPv4 SMTP-хоста ' . $smtp_host . ' — проверка PTR пропущена.',
                    'details' => array(),
                    'records' => array(),
                );
            }
        }

        $reverse_name = implode( '.', array_reverse( explode( '.', $ip ) ) ) . '.in-addr.arpa';
        $ptr_result   = self::query( $reverse_name, 'PTR' );

        if ( ! $ptr_result['ok'] ) {
            return array(
                'status'  => 'warning',
                'message' => 'Не удалось проверить PTR для ' . $ip . ': ' . $ptr_result['error'],
                'details' => array(),
                'records' => array(),
            );
        }

        $ptr_hosts = array();

        foreach ( $ptr_result['answers'] as $answer ) {
            if ( 12 === (int) $answer['type'] ) {
                $ptr_hosts[] = rtrim( $answer['data'], '.' );
            }
        }

        if ( array() === $ptr_hosts ) {
            return array(
                'status'  => 'warning',
                'message' => 'PTR-запись для IP ' . $ip . ' не найдена.',
                'details' => array(),
                'records' => array(),
            );
        }

        $details = array( 'IP: ' . $ip, 'PTR: ' . implode( ', ', $ptr_hosts ) );
        $matched = false;

        foreach ( $ptr_hosts as $ptr_host ) {
            $forward = self::query( $ptr_host, 'A' );

            if ( ! $forward['ok'] ) {
                continue;
            }

            foreach ( $forward['answers'] as $answer ) {
                if ( 1 === (int) $answer['type'] && $answer['data'] === $ip ) {
                    $matched = true;
                    break 2;
                }
            }
        }

        if ( ! $matched ) {
            return array(
                'status'  => 'warning',
                'message' => 'PTR для IP ' . $ip . ' не подтверждается прямой A-записью (FCrDNS не совпадает).',
                'details' => $details,
                'records' => $ptr_hosts,
            );
        }

        if ( ! $is_ipv4 && ! in_array( $smtp_host, array_map( 'strtolower', $ptr_hosts ), true ) ) {
            return array(
                'status'  => 'warning',
                'message' => 'PTR для IP ' . $ip . ' указывает на другой хост, чем SMTP-хост ' . $smtp_host . '.',
                'details' => $details,
                'records' => $ptr_hosts,
            );
        }

        return array(
            'status'  => 'ok',
            'message' => 'PTR и прямая A-запись совпадают для ' . $ip . '.',
            'details' => $details,
            'records' => $ptr_hosts,
        );
    }

    /**
     * @param array<int, array<string, mixed>> $answers
     * @return list<string>
     */
    private static function extract_txt( array $answers ): array {
        $records = array();

        foreach ( $answers as $answer ) {
            if ( 16 !== (int) ( $answer['type'] ?? 0 ) ) {
                continue;
            }
            $records[] = self::txt_decode( (string) ( $answer['data'] ?? '' ) );
        }

        return $records;
    }

    /**
     * @param string $message
     * @param float $time
     * @return array<string, mixed>
     */
    private static function error_result( string $message, float $time = 0.0 ): array {
        return array(
            'ok'       => false,
            'nxdomain' => false,
            'status'   => null,
            'answers'  => array(),
            'error'    => $message,
            'time'     => $time,
        );
    }

    /**
     * Аварийный локальный fallback — выключен по умолчанию из-за долгих таймаутов.
     *
     * @param string $name
     * @param string $type
     * @param array<string, mixed> $current
     * @return array<string, mixed>
     */
    private static function maybe_local_fallback( string $name, string $type, array $current ): array {
        if ( ! apply_filters( 'npe_mail_allow_local_dns', false ) ) {
            return $current;
        }

        if ( ! function_exists( 'dns_get_record' ) ) {
            return $current;
        }

        $map = array(
            'A'     => DNS_A,
            'AAAA'  => DNS_AAAA,
            'MX'    => DNS_MX,
            'TXT'   => DNS_TXT,
            'PTR'   => DNS_PTR,
            'CNAME' => DNS_CNAME,
        );

        if ( ! isset( $map[ $type ] ) ) {
            return $current;
        }

        $records = @dns_get_record( $name, $map[ $type ] );
        if ( false === $records ) {
            return $current;
        }

        $numeric = array(
            'A'     => 1,
            'AAAA'  => 28,
            'MX'    => 15,
            'TXT'   => 16,
            'PTR'   => 12,
            'CNAME' => 5,
        );
        $answers = array();

        foreach ( $records as $record ) {
            $data = '';

            if ( isset( $record['txt'] ) ) {
                $data = '"' . $record['txt'] . '"';
            } elseif ( isset( $record['ip'] ) ) {
                $data = (string) $record['ip'];
            } elseif ( isset( $record['ipv6'] ) ) {
                $data = (string) $record['ipv6'];
            } elseif ( isset( $record['target'] ) ) {
                $data = ( isset( $record['pri'] ) ? $record['pri'] . ' ' : '' ) . (string) $record['target'];
            }

            $type_name = strtoupper( (string) ( $record['type'] ?? '' ) );
            $answers[] = array(
                'name' => (string) ( $record['host'] ?? $name ),
                'type' => $numeric[ $type_name ] ?? 0,
                'ttl'  => (int) ( $record['ttl'] ?? 0 ),
                'data' => $data,
            );
        }

        return array(
            'ok'       => true,
            'nxdomain' => array() === $answers,
            'status'   => array() === $answers ? 3 : 0,
            'answers'  => $answers,
            'error'    => '',
            'time'     => 0.0,
            'fallback' => true,
        );
    }

    /**
     * @param string $text
     * @param int $limit
     */
    private static function truncate( string $text, int $limit ): string {
        if ( strlen( $text ) <= $limit ) {
            return $text;
        }

        return substr( $text, 0, $limit ) . '…';
    }
}
