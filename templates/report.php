<?php
/**
 * Отчёт последнего ручного запуска.
 *
 * @package NigmaPress\MailCheck
 *
 * @var array<string, mixed> $report
 * @var bool $health_supported
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$status_labels = array(
    'ok'      => 'OK',
    'info'    => 'Инфо',
    'warning' => 'Внимание',
    'error'   => 'Ошибка',
);

$overall        = (string) ( $report['overall'] ?? 'ok' );
$overall_labels = array(
    'ok'      => 'Всё хорошо',
    'warning' => 'Есть предупреждения',
    'error'   => 'Есть ошибки',
);
$overall_label  = $overall_labels[ $overall ] ?? 'Нет данных';
$counts         = isset( $report['counts'] ) && is_array( $report['counts'] ) ? $report['counts'] : array();
$checks         = isset( $report['checks'] ) && is_array( $report['checks'] ) ? $report['checks'] : array();
$plugins        = isset( $report['plugins'] ) && is_array( $report['plugins'] ) ? $report['plugins'] : array();
$forms          = isset( $report['forms'] ) && is_array( $report['forms'] ) ? $report['forms'] : array();
$send           = isset( $report['send'] ) && is_array( $report['send'] ) ? $report['send'] : array();
$cf7            = isset( $report['cf7'] ) && is_array( $report['cf7'] ) ? $report['cf7'] : array();
$dns            = isset( $report['dns'] ) && is_array( $report['dns'] ) ? $report['dns'] : array();
$when           = wp_date( 'd.m.Y H:i', (int) ( $report['time'] ?? time() ) );

$sections = array(
    'environment' => 'Окружение WordPress и SMTP-плагины',
    'cf7'         => 'Contact Form 7',
    'send'        => 'Тестовая отправка письма',
    'dns'         => 'DNS и домен',
);

$by_section = array();

foreach ( $checks as $check ) {
    $section                  = (string) ( $check['section'] ?? 'environment' );
    $by_section[ $section ][] = $check;
}
?>
<section class="npe-card">
    <div class="npe-card__head">
        <h2>Последний отчёт</h2>
        <span class="npe-badge npe-mail-badge--<?php echo esc_attr( $overall ); ?>">
            <?php echo esc_html( $overall_label ); ?>
        </span>
    </div>

    <p class="npe-mail-meta">
        Запуск: <strong><?php echo esc_html( $when ); ?></strong>
        · Получатель теста: <strong><?php echo esc_html( (string) ( $report['recipient'] ?? '—' ) ); ?></strong>
        · Ошибок: <strong><?php echo (int) ( $counts['error'] ?? 0 ); ?></strong>
        · Предупреждений: <strong><?php echo (int) ( $counts['warning'] ?? 0 ); ?></strong>
        · Инфо: <strong><?php echo (int) ( $counts['info'] ?? 0 ); ?></strong>
        · OK: <strong><?php echo (int) ( $counts['ok'] ?? 0 ); ?></strong>
    </p>

    <?php if ( ! empty( $health_supported ) ) : ?>
        <p class="npe-muted">Отчёт доступен в Health → Notice плагина nigmapress-events.</p>
    <?php endif; ?>
</section>

<?php foreach ( $sections as $section_id => $section_label ) : ?>
    <?php if ( empty( $by_section[ $section_id ] ) ) : ?>
        <?php continue; ?>
    <?php endif; ?>
    <section class="npe-card">
        <div class="npe-card__head">
            <h2><?php echo esc_html( $section_label ); ?></h2>
        </div>

        <ul class="npe-mail-checks">
            <?php foreach ( $by_section[ $section_id ] as $check ) : ?>
                <?php $status = (string) ( $check['status'] ?? 'info' ); ?>
                <li class="npe-mail-check npe-mail-check--<?php echo esc_attr( $status ); ?>">
                    <div class="npe-mail-check__head">
                        <span class="npe-mail-status npe-mail-status--<?php echo esc_attr( $status ); ?>">
                            <?php echo esc_html( $status_labels[ $status ] ?? $status ); ?>
                        </span>
                        <strong><?php echo esc_html( (string) ( $check['label'] ?? '' ) ); ?></strong>
                    </div>
                    <p class="npe-mail-check__message"><?php echo esc_html( (string) ( $check['message'] ?? '' ) ); ?></p>
                    <?php if ( ! empty( $check['details'] ) && is_array( $check['details'] ) ) : ?>
                        <details class="npe-mail-details">
                            <summary>Подробности</summary>
                            <ul>
                                <?php foreach ( $check['details'] as $detail ) : ?>
                                    <li><?php echo esc_html( (string) $detail ); ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </details>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>

        <?php if ( 'cf7' === $section_id && ! empty( $cf7['active'] ) && array() !== $forms ) : ?>
            <h3>Формы</h3>
            <div class="npe-mail-table-wrap">
                <table class="widefat striped npe-mail-table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Название</th>
                            <th>Получатель (Mail)</th>
                            <th>Mail (2)</th>
                            <th>Замечания</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ( $forms as $form ) : ?>
                            <?php
                            $notes = isset( $form['notes'] ) && is_array( $form['notes'] ) ? $form['notes'] : array();
                            ?>
                            <tr>
                                <td><?php echo (int) ( $form['id'] ?? 0 ); ?></td>
                                <td>
                                    <strong><?php echo esc_html( (string) ( $form['title'] ?? '—' ) ); ?></strong>
                                    <?php if ( empty( $form['mail_active'] ) ) : ?>
                                        <div class="npe-muted">Mail отключён</div>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo esc_html( '' !== (string) ( $form['recipient'] ?? '' ) ? (string) $form['recipient'] : '—' ); ?></td>
                                <td>
                                    <?php echo ! empty( $form['mail2_active'] ) ? 'Вкл' : 'Выкл'; ?>
                                    <?php if ( ! empty( $form['mail2_active'] ) && '' !== (string) ( $form['mail2_recipient'] ?? '' ) ) : ?>
                                        <div class="npe-muted"><?php echo esc_html( (string) $form['mail2_recipient'] ); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ( array() === $notes ) : ?>
                                        <span class="npe-mail-status npe-mail-status--ok">OK</span>
                                    <?php else : ?>
                                        <div class="npe-mail-notices">
                                            <?php foreach ( $notes as $note ) : ?>
                                                <?php $note_status = (string) ( $note['status'] ?? 'info' ); ?>
                                                <div class="npe-mail-notice npe-mail-notice--<?php echo esc_attr( $note_status ); ?>">
                                                    <?php echo esc_html( (string) ( $note['text'] ?? '' ) ); ?>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
<?php endforeach; ?>

<?php if ( array() !== $plugins ) : ?>
    <section class="npe-card">
        <div class="npe-card__head">
            <h2>Почтовые плагины и хуки</h2>
        </div>
        <div class="npe-mail-table-wrap">
            <table class="widefat striped npe-mail-table">
                <thead>
                    <tr>
                        <th>Плагин</th>
                        <th>Транспорт</th>
                        <th>Активен</th>
                        <th>Хуки</th>
                        <th>Настройки</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ( $plugins as $plugin ) : ?>
                        <?php
                        $config = isset( $plugin['config'] ) && is_array( $plugin['config'] ) ? $plugin['config'] : array();
                        ?>
                        <tr>
                            <td>
                                <strong><?php echo esc_html( (string) ( $plugin['name'] ?? '—' ) ); ?></strong>
                                <div class="npe-muted"><?php echo esc_html( (string) ( $plugin['slug'] ?? '' ) ); ?></div>
                            </td>
                            <td><?php echo ! empty( $plugin['transport'] ) ? 'Да' : 'Нет'; ?></td>
                            <td><?php echo ! empty( $plugin['active'] ) ? 'Да' : 'Нет'; ?></td>
                            <td>
                                <?php
                                $plugin_hooks = isset( $plugin['hooks'] ) && is_array( $plugin['hooks'] ) ? $plugin['hooks'] : array();
                                echo esc_html( array() !== $plugin_hooks ? implode( ', ', $plugin_hooks ) : '—' );
                                ?>
                            </td>
                            <td>
                                <?php echo esc_html( (string) ( $config['label'] ?? '—' ) ); ?>
                                <?php if ( ! empty( $config['details'] ) && is_array( $config['details'] ) ) : ?>
                                    <details class="npe-mail-details">
                                        <summary>Подробности</summary>
                                        <ul>
                                            <?php foreach ( $config['details'] as $detail ) : ?>
                                                <li><?php echo esc_html( (string) $detail ); ?></li>
                                            <?php endforeach; ?>
                                        </ul>
                                    </details>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>

<?php if ( array() !== $send ) : ?>
    <?php
    $snapshot = isset( $send['snapshot'] ) && is_array( $send['snapshot'] ) ? $send['snapshot'] : array();
    $sent     = ! empty( $send['sent'] );
    $error    = (string) ( $send['error'] ?? '' );
    $debug    = (string) ( $send['debug'] ?? '' );
    $snap_map = array(
        'mailer'           => 'PHPMailer Mailer',
        'host'             => 'SMTP-хост',
        'port'             => 'SMTP-порт',
        'secure'           => 'Шифрование',
        'auto_tls'         => 'SMTPAutoTLS',
        'smtp_auth'        => 'SMTP-авторизация',
        'username_set'     => 'Логин задан',
        'from'             => 'From',
        'from_name'        => 'FromName',
        'sender'           => 'Sender',
        'return_path'      => 'ReturnPath',
        'timeout'          => 'Таймаут',
        'dkim_domain'      => 'DKIM-домен',
        'dkim_selector'    => 'DKIM-селектор',
        'dkim_private_set' => 'DKIM-ключ задан',
    );
    ?>
    <section class="npe-card">
        <div class="npe-card__head">
            <h2>Параметры тестовой отправки</h2>
            <span class="npe-badge npe-mail-badge--<?php echo esc_attr( $sent ? 'ok' : 'error' ); ?>">
                <?php echo esc_html( $sent ? 'wp_mail() = true' : 'wp_mail() = false' ); ?>
            </span>
        </div>

        <?php if ( '' !== $error ) : ?>
            <p class="npe-mail-error-text">Ошибка: <?php echo esc_html( $error ); ?></p>
        <?php endif; ?>

        <?php if ( array() !== $snapshot ) : ?>
            <div class="npe-mail-table-wrap">
                <table class="widefat striped npe-mail-table">
                    <tbody>
                        <?php foreach ( $snap_map as $key => $label ) : ?>
                            <?php if ( ! array_key_exists( $key, $snapshot ) ) : ?>
                                <?php continue; ?>
                            <?php endif; ?>
                            <?php
                            $value = $snapshot[ $key ];
                            if ( is_bool( $value ) ) {
                                $display = $value ? 'да' : 'нет';
                            } elseif ( '' === (string) $value || 0 === $value ) {
                                $display = '—';
                            } else {
                                $display = (string) $value;
                            }
                            ?>
                            <tr>
                                <th scope="row"><?php echo esc_html( $label ); ?></th>
                                <td><?php echo esc_html( $display ); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

        <?php if ( '' !== $debug ) : ?>
            <details class="npe-mail-details">
                <summary>SMTP debug</summary>
                <pre class="npe-mail-debug"><?php echo esc_html( $debug ); ?></pre>
            </details>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php if ( ! empty( $dns['domain'] ) ) : ?>
    <section class="npe-card">
        <div class="npe-card__head">
            <h2>Домен для DNS-проверки</h2>
        </div>
        <p class="npe-mail-meta">
            Домен: <strong><?php echo esc_html( (string) $dns['domain'] ); ?></strong>
            · Отправитель: <strong><?php echo esc_html( '' !== (string) ( $dns['sender_email'] ?? '' ) ? (string) $dns['sender_email'] : '—' ); ?></strong>
        </p>
        <p class="npe-muted">DNS-запросы выполнялись через DoH с таймаутом; результаты закэшированы. Локальный DNS по умолчанию не используется, чтобы не подвешивать страницу.</p>
    </section>
<?php endif; ?>
