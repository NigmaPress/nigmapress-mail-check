( function () {
    'use strict';

    var cfg = window.NpeMailCheck || {};
    var form = document.getElementById( 'npe-mail-run-form' );
    var button = document.getElementById( 'npe-mail-run' );
    var spinner = document.getElementById( 'npe-mail-spinner' );
    var recipientInput = document.getElementById( 'npe-mail-recipient' );
    var selectorInput = document.getElementById( 'npe-mail-dkim-selector' );
    var progress = document.getElementById( 'npe-mail-progress' );
    var progressText = document.getElementById( 'npe-mail-progress-text' );
    var stepsList = document.getElementById( 'npe-mail-steps' );
    var errorBox = document.getElementById( 'npe-mail-run-error' );

    if ( ! form || ! button || ! recipientInput || ! progress || ! stepsList ) {
        return;
    }

    var i18n = cfg.i18n || {};

    function setBusy( busy ) {
        button.disabled = busy;
        if ( spinner ) {
            spinner.hidden = ! busy;
        }
    }

    function clearError() {
        if ( ! errorBox ) {
            return;
        }
        errorBox.textContent = '';
        errorBox.hidden = true;
    }

    function showError( message ) {
        if ( ! errorBox ) {
            window.alert( message );
            return;
        }
        errorBox.textContent = message;
        errorBox.hidden = false;
    }

    function stepItem( step ) {
        return stepsList.querySelector( '[data-step="' + step + '"]' );
    }

    function resetSteps() {
        var items = stepsList.querySelectorAll( '.npe-mail-step' );
        Array.prototype.forEach.call( items, function ( item ) {
            item.classList.remove( 'is-current', 'is-done', 'is-warning', 'is-error' );
        } );
    }

    function markStep( step, status ) {
        var item = stepItem( step );
        if ( ! item ) {
            return;
        }
        item.classList.remove( 'is-current', 'is-done', 'is-warning', 'is-error' );
        if ( status === 'ok' || status === 'info' ) {
            item.classList.add( 'is-done' );
        } else if ( status === 'warning' ) {
            item.classList.add( 'is-warning' );
        } else if ( status === 'error' ) {
            item.classList.add( 'is-error' );
        }
    }

    function currentStep( step ) {
        var item = stepItem( step );
        if ( item ) {
            item.classList.add( 'is-current' );
        }
    }

    function request( action, data ) {
        var body = new FormData();
        body.append( 'action', action );
        body.append( 'nonce', cfg.nonce || '' );

        Object.keys( data || {} ).forEach( function ( key ) {
            body.append( key, data[ key ] );
        } );

        return window.fetch( cfg.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            body: body
        } ).then( function ( response ) {
            return response.text().then( function ( text ) {
                if ( ! response.ok ) {
                    var errorMessage = '';
                    try {
                        var errorJson = JSON.parse( text );
                        if ( errorJson && errorJson.data && errorJson.data.message ) {
                            errorMessage = errorJson.data.message;
                        }
                    } catch ( e ) {
                        errorMessage = '';
                    }
                    throw new Error( errorMessage || i18n.networkError || 'Ошибка сервера.' );
                }

                var json;
                try {
                    json = JSON.parse( text );
                } catch ( e ) {
                    throw new Error( i18n.networkError || 'Некорректный ответ сервера.' );
                }

                if ( ! json || ! json.success ) {
                    var message = json && json.data && json.data.message ? json.data.message : ( i18n.error || 'Ошибка запроса.' );
                    throw new Error( message );
                }

                return json.data;
            } );
        } );
    }

    function run() {
        clearError();

        if ( typeof form.reportValidity === 'function' && ! form.reportValidity() ) {
            return;
        }

        var recipient = String( recipientInput.value || '' ).trim();
        if ( '' === recipient ) {
            showError( 'Поле Email обязательно для заполнения.' );
            recipientInput.focus();
            return;
        }

        setBusy( true );
        progress.hidden = false;
        progressText.textContent = i18n.running || 'Идёт проверка…';
        resetSteps();

        var token = '';
        var steps = [];

        request( 'npe_mail_start', {
            recipient: recipient,
            dkim_selector: selectorInput ? String( selectorInput.value || '' ).trim() : ''
        } ).then( function ( start ) {
            token = start.token;
            steps = Array.isArray( start.steps ) ? start.steps : [];
            if ( ! steps.length ) {
                throw new Error( 'Сервер не вернул шаги проверки.' );
            }

            var chain = Promise.resolve();
            steps.forEach( function ( step ) {
                chain = chain.then( function () {
                    currentStep( step );
                    var label = ( cfg.labels && cfg.labels[ step ] ) ? cfg.labels[ step ] : step;
                    progressText.textContent = ( i18n.running || 'Идёт проверка…' ) + ' ' + label;
                    return request( 'npe_mail_step', {
                        token: token,
                        step: step
                    } ).then( function ( result ) {
                        var summary = result.summary || {};
                        markStep( step, summary.status || 'ok' );
                        return result;
                    } );
                } );
            } );

            return chain;
        } ).then( function () {
            progressText.textContent = i18n.reload || 'Проверка завершена, обновляем отчёт…';
            window.setTimeout( function () {
                window.location.reload();
            }, 350 );
        } ).catch( function ( error ) {
            var active = stepsList.querySelector( '.npe-mail-step.is-current' );
            if ( active ) {
                active.classList.remove( 'is-current' );
                active.classList.add( 'is-error' );
            }
            progressText.textContent = i18n.error || 'Не удалось завершить проверку';
            showError( ( i18n.error || 'Не удалось завершить проверку' ) + ': ' + ( error && error.message ? error.message : 'неизвестная ошибка' ) );
            setBusy( false );
        } );
    }

    form.addEventListener( 'submit', function ( event ) {
        event.preventDefault();
        run();
    } );

    button.addEventListener( 'click', run );
} )();
