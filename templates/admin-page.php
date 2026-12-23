<?php
/**
 * Страница «Проверка почты».
 *
 * @package NigmaPress\MailCheck
 *
 * @var array<string, mixed>|null $last_report
 * @var string $admin_email
 * @var string $last_selector
 * @var bool   $health_supported
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
?>
<div class="wrap">
    <div class="npe-wrap npe-mail-wrap">
        <div class="npe-header">
            <div class="npe-header__icon" aria-hidden="true">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                    <rect x="3" y="5" width="18" height="14" rx="2"></rect>
                    <path stroke-linecap="round" stroke-linejoin="round" d="M3.5 7l8.5 6 8.5-6"></path>
                </svg>
            </div>
            <div>
                <h1>Проверка почты от NigmaPress</h1>
                <p class="npe-muted">Проверка почты, SMTP и форм Contact Form 7. Запуск только вручную.</p>
            </div>
        </div>

        <section class="npe-card">
            <div class="npe-card__head">
                <h2>Протестировать отправку форм</h2>
                <span class="npe-badge">Только вручную</span>
            </div>

            <p>Проверит SMTP-плагины, PHPMailer, формы CF7 и DNS, затем отправит одно тестовое письмо через <code>wp_mail()</code>.</p>

            <details class="npe-mail-details npe-mail-description">
                <summary>Подробнее о проверке</summary>
                <ul>
                    <li><strong>Contact Form 7:</strong> получатели, Mail (2), <code>skip_mail</code>/<code>demo_mode</code>, теги полей, Reply-To.</li>
                    <li><strong>Общая часть:</strong> активные SMTP-плагины и конфликты хуков, параметры PHPMailer, DNS через DoH (MX, SPF, DMARC, DKIM, PTR), тестовая отправка с перехватом ошибок и SMTP-debug. Работает и без CF7 — для любых форм, отправляющих через <code>wp_mail()</code>.</li>
                    <li>Заявки CF7 не создаются, настройки форм и плагинов не изменяются.</li>
                </ul>
            </details>

            <form id="npe-mail-run-form" class="npe-mail-form" method="post" action="">
                <div class="npe-mail-field">
                    <label for="npe-mail-recipient">Email для тестового письма <span class="npe-mail-required">*</span></label>
                    <input type="email" id="npe-mail-recipient" name="recipient" class="regular-text" required
                           value="<?php echo esc_attr( $admin_email ); ?>">
                    <p class="description">Обязательное поле. По умолчанию — текущий email администратора.</p>
                </div>

                <div class="npe-mail-field">
                    <label for="npe-mail-dkim-selector">DKIM-селектор <span class="npe-mail-optional">(необязательно)</span></label>
                    <input type="text" id="npe-mail-dkim-selector" name="dkim_selector" class="regular-text"
                           value="<?php echo esc_attr( $last_selector ); ?>" placeholder="например, mail или selector1">
                    <p class="description">Если пусто — селектор возьмётся из PHPMailer после тестовой отправки.</p>
                </div>

                <div class="npe-actions npe-mail-actions">
                    <button type="button" id="npe-mail-run" class="npe-btn npe-btn--primary">Протестировать отправку форм</button>
                    <span class="npe-mail-spinner" id="npe-mail-spinner" hidden aria-hidden="true"></span>
                </div>
            </form>

            <noscript>
                <p class="npe-muted">Для запуска проверки включите JavaScript: worker запускается по кнопке через AJAX.</p>
            </noscript>

            <div id="npe-mail-progress" class="npe-mail-progress" hidden aria-live="polite">
                <p id="npe-mail-progress-text" class="npe-mail-progress__text"></p>
                <ol id="npe-mail-steps" class="npe-mail-steps">
                    <?php foreach ( \NigmaPress\MailCheck\Worker::step_labels() as $step_id => $step_label ) : ?>
                        <li class="npe-mail-step" data-step="<?php echo esc_attr( $step_id ); ?>">
                            <span class="npe-mail-step__marker" aria-hidden="true"></span>
                            <span class="npe-mail-step__label"><?php echo esc_html( $step_label ); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ol>
            </div>

            <div id="npe-mail-run-error" class="npe-alert npe-alert--error npe-mail-error" hidden role="alert"></div>
        </section>

        <?php if ( null !== $last_report ) : ?>
            <?php
            $report = $last_report;
            include NPE_MAIL_DIR . 'templates/report.php';
            ?>
        <?php else : ?>
            <section class="npe-card npe-mail-empty">
                <div class="npe-card__head">
                    <h2>Последний отчёт</h2>
                </div>
                <p>Проверка ещё не запускалась. Нажмите «Протестировать отправку форм» — результат появится здесь и сохранится до следующего запуска.</p>
                <?php if ( ! empty( $health_supported ) ) : ?>
                    <p class="npe-muted">При активном nigmapress-events отчёт доступен в Health → Notice.</p>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </div>
</div>
