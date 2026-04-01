/**
 * WP AutoTranslate — Script frontend
 * Gestisce:
 * 1. Toggle dropdown [wpat_select] e [wpat_switcher]
 * 2. Propagazione automatica del parametro ?lang= su tutti i link interni
 *    (garantisce che la lingua scelta venga mantenuta navigando tra le pagine)
 * 3. Sincronizzazione cookie + localStorage per compatibilità con cache server
 */
(function () {
    'use strict';

    // =========================================================================
    // Utilità: legge il cookie wpat_lang
    // =========================================================================
    function getCookie( name ) {
        var match = document.cookie.match( new RegExp( '(?:^|;\\s*)' + name + '=([^;]*)' ) );
        return match ? decodeURIComponent( match[1] ) : null;
    }

    // =========================================================================
    // Utilità: imposta il cookie wpat_lang (30 giorni)
    // =========================================================================
    function setCookie( name, value, days ) {
        var expires = new Date( Date.now() + days * 864e5 ).toUTCString();
        var secure  = location.protocol === 'https:' ? '; Secure' : '';
        document.cookie = name + '=' + encodeURIComponent( value )
            + '; expires=' + expires
            + '; path=/'
            + secure;
    }

    // =========================================================================
    // Ottieni la lingua corrente dalla URL o dal cookie/localStorage
    // =========================================================================
    function getCurrentLang() {
        // 1. Parametro GET nella URL corrente
        var urlParams = new URLSearchParams( window.location.search );
        var langFromUrl = urlParams.get( 'lang' );
        if ( langFromUrl ) {
            // Salva in localStorage per persistenza cross-page
            try { localStorage.setItem( 'wpat_lang', langFromUrl ); } catch(e) {}
            setCookie( 'wpat_lang', langFromUrl, 30 );
            return langFromUrl;
        }

        // 2. localStorage (più affidabile del cookie con server cache)
        try {
            var langFromStorage = localStorage.getItem( 'wpat_lang' );
            if ( langFromStorage ) return langFromStorage;
        } catch(e) {}

        // 3. Cookie
        var langFromCookie = getCookie( 'wpat_lang' );
        if ( langFromCookie ) return langFromCookie;

        return null;
    }

    // =========================================================================
    // Propaga ?lang= su tutti i link interni della pagina
    // Se la lingua è quella sorgente, rimuove ?lang= dai link (URL puliti).
    // =========================================================================
    function propagateLangToLinks( lang ) {
        if ( ! lang ) return;

        var sourceLang = ( typeof wpat_config !== 'undefined' && wpat_config.source_lang )
            ? wpat_config.source_lang
            : 'en';

        var isSourceLang = ( lang === sourceLang );
        var siteHost     = window.location.hostname;

        document.querySelectorAll( 'a[href]' ).forEach( function ( a ) {
            var href = a.getAttribute( 'href' );

            // Salta link vuoti, ancore, mailto, tel, javascript
            if ( ! href || href.charAt(0) === '#' || /^(mailto:|tel:|javascript:)/i.test( href ) ) return;

            // Salta link del plugin stesso (cambio lingua)
            if ( a.closest( '.wpat-flags-inline, .wpat-select-dropdown, .wpat-dropdown' ) ) return;

            try {
                var url = new URL( href, window.location.href );
                if ( url.hostname && url.hostname !== siteHost ) return;

                if ( isSourceLang ) {
                    // Lingua sorgente: rimuovi ?lang= se presente → URL puliti
                    if ( url.searchParams.has( 'lang' ) ) {
                        url.searchParams.delete( 'lang' );
                        a.setAttribute( 'href', url.pathname + url.search + url.hash );
                    }
                } else {
                    // Lingua extra: aggiungi/aggiorna ?lang=
                    if ( url.searchParams.get( 'lang' ) !== lang ) {
                        url.searchParams.set( 'lang', lang );
                        a.setAttribute( 'href', url.pathname + url.search + url.hash );
                    }
                }
            } catch(e) {}
        } );
    }

    // =========================================================================
    // Rilevamento automatico lingua browser (opzionale, se abilitato in admin)
    // =========================================================================
    function detectBrowserLang() {
        if ( typeof wpat_config === 'undefined' ) return;
        if ( ! wpat_config.auto_detect_lang ) return;
        // Non reindirizzare gli utenti loggati (admin, editor, ecc.)
        if ( wpat_config.is_logged_in ) return;

        // Esegui solo alla prima visita della sessione (non se l'utente ha già scelto)
        var alreadyDetected = sessionStorage.getItem( 'wpat_browser_detected' );
        if ( alreadyDetected ) return;

        // Se c'è già un ?lang= nella URL o una scelta salvata, non sovrascrivere
        var urlParams = new URLSearchParams( window.location.search );
        if ( urlParams.get( 'lang' ) ) {
            sessionStorage.setItem( 'wpat_browser_detected', '1' );
            return;
        }
        try {
            if ( localStorage.getItem( 'wpat_lang' ) ) {
                sessionStorage.setItem( 'wpat_browser_detected', '1' );
                return;
            }
        } catch(e) {}

        var sourceLang     = wpat_config.source_lang || 'en';
        var supportedLangs = wpat_config.supported_langs || [];

        // Leggi la lingua del browser (es. 'it-IT' → 'it', 'en-US' → 'en')
        var browserLang = ( navigator.language || navigator.userLanguage || '' ).toLowerCase();
        var browserCode = browserLang.split( '-' )[0]; // prendi solo il codice principale

        // Segna che il rilevamento è avvenuto (evita loop)
        sessionStorage.setItem( 'wpat_browser_detected', '1' );

        // Se la lingua del browser è quella sorgente, non fare nulla
        if ( browserCode === sourceLang ) return;

        // Controlla se la lingua del browser è tra quelle supportate
        if ( supportedLangs.indexOf( browserCode ) === -1 ) return;

        // Reindirizza aggiungendo ?lang=XX alla URL corrente
        var newUrl = new URL( window.location.href );
        newUrl.searchParams.set( 'lang', browserCode );
        window.location.replace( newUrl.toString() );
    }

    document.addEventListener( 'DOMContentLoaded', function () {

        // Rilevamento automatico lingua browser (prima di tutto il resto)
        detectBrowserLang();

        var currentLang = getCurrentLang();

        // Propaga la lingua su tutti i link interni
        if ( currentLang ) {
            propagateLangToLinks( currentLang );
        }

        // Quando l'utente clicca su una bandiera/opzione lingua, salva in localStorage
        var sourceLangForClick = ( typeof wpat_config !== 'undefined' && wpat_config.source_lang )
            ? wpat_config.source_lang : 'en';

        document.querySelectorAll( '.wpat-flag-btn, .wpat-select-option a, .wpat-lang-option a' ).forEach( function ( el ) {
            el.addEventListener( 'click', function () {
                var url = new URL( el.getAttribute( 'href' ), window.location.href );
                var lang = url.searchParams.get( 'lang' );
                if ( lang ) {
                    if ( lang === sourceLangForClick ) {
                        // Lingua sorgente: pulisci storage e cookie
                        try { localStorage.removeItem( 'wpat_lang' ); } catch(e) {}
                        setCookie( 'wpat_lang', '', -1 );
                    } else {
                        try { localStorage.setItem( 'wpat_lang', lang ); } catch(e) {}
                        setCookie( 'wpat_lang', lang, 30 );
                    }
                }
            } );
        } );

        // =====================================================================
        // [wpat_select] — dropdown bandiera-only nel trigger
        // =====================================================================
        document.querySelectorAll( '.wpat-select-wrap' ).forEach( function ( wrap ) {
            var trigger  = wrap.querySelector( '.wpat-select-trigger' );
            var dropdown = wrap.querySelector( '.wpat-select-dropdown' );
            if ( ! trigger || ! dropdown ) return;

            trigger.addEventListener( 'click', function ( e ) {
                e.stopPropagation();
                var isOpen = wrap.classList.contains( 'wpat-select-open' );
                // Chiude tutti gli altri wpat-select aperti
                document.querySelectorAll( '.wpat-select-wrap.wpat-select-open' ).forEach( function ( w ) {
                    w.classList.remove( 'wpat-select-open' );
                    w.querySelector( '.wpat-select-trigger' ).setAttribute( 'aria-expanded', 'false' );
                } );
                if ( ! isOpen ) {
                    wrap.classList.add( 'wpat-select-open' );
                    trigger.setAttribute( 'aria-expanded', 'true' );
                }
            } );
        } );

        // =====================================================================
        // [wpat_switcher] — dropdown con bandiera + nome lingua
        // =====================================================================
        document.querySelectorAll( '.wpat-lang-switcher' ).forEach( function ( switcher ) {
            var trigger = switcher.querySelector( '.wpat-current-lang' );
            if ( ! trigger ) return;

            trigger.addEventListener( 'click', function ( e ) {
                e.stopPropagation();
                var isOpen = switcher.classList.contains( 'wpat-open' );
                document.querySelectorAll( '.wpat-lang-switcher.wpat-open' ).forEach( function ( el ) {
                    el.classList.remove( 'wpat-open' );
                } );
                if ( ! isOpen ) {
                    switcher.classList.add( 'wpat-open' );
                }
            } );
        } );

        // =====================================================================
        // Chiusura globale al click esterno e tasto Escape
        // =====================================================================
        document.addEventListener( 'click', function () {
            document.querySelectorAll( '.wpat-lang-switcher.wpat-open' ).forEach( function ( el ) {
                el.classList.remove( 'wpat-open' );
            } );
            document.querySelectorAll( '.wpat-select-wrap.wpat-select-open' ).forEach( function ( w ) {
                w.classList.remove( 'wpat-select-open' );
                var t = w.querySelector( '.wpat-select-trigger' );
                if ( t ) t.setAttribute( 'aria-expanded', 'false' );
            } );
        } );

        document.addEventListener( 'keydown', function ( e ) {
            if ( e.key === 'Escape' ) {
                document.querySelectorAll( '.wpat-lang-switcher.wpat-open' ).forEach( function ( el ) {
                    el.classList.remove( 'wpat-open' );
                } );
                document.querySelectorAll( '.wpat-select-wrap.wpat-select-open' ).forEach( function ( w ) {
                    w.classList.remove( 'wpat-select-open' );
                    var t = w.querySelector( '.wpat-select-trigger' );
                    if ( t ) t.setAttribute( 'aria-expanded', 'false' );
                } );
            }
        } );

    } );

})();
