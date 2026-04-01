=== WP AutoTranslate ===
Contributors: (il tuo username WordPress)
Tags: translation, google translate, multilingual, language switcher, cache
Requires at least: 5.8
Tested up to: 6.7
Stable tag: 1.5.0
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Traduzione automatica EN↔IT (e altre lingue) tramite Google Translate API con cache interna su file. Nessun dato nel database.

== Description ==

WP AutoTranslate traduce il tuo sito WordPress al volo usando Google Cloud Translation API v2.

**Caratteristiche principali:**

* Traduzione automatica tramite Google Translate API (Neural MT)
* Cache delle traduzioni su file — nessun dato aggiunto al database WordPress
* Selettore lingua con bandiere emoji nel menu di navigazione
* Shortcode `[wpat_switcher]` per inserire il selettore ovunque
* Supporto per qualsiasi coppia di lingue (configurabile)
* Scadenza cache configurabile (default: 30 giorni)
* Pannello admin semplice con statistiche cache e pulsante svuota cache
* Compatibile con tutti i temi WordPress standard

**Come funziona:**

1. L'utente clicca su una lingua nel menu
2. Il plugin intercetta l'HTML della pagina tramite output buffering
3. Controlla la cache locale: se la traduzione esiste, la usa immediatamente
4. Se non esiste, chiama Google Translate API e salva il risultato in cache
5. La pagina viene servita tradotta — nessun post duplicato, nessuna tabella extra nel DB

== Installation ==

1. Carica la cartella `wp-autotranslate` nella directory `/wp-content/plugins/`
2. Attiva il plugin dal menu "Plugin" di WordPress
3. Vai su **Impostazioni → AutoTranslate**
4. Inserisci la tua **Google Cloud Translation API Key**
5. Configura la lingua sorgente e le lingue disponibili
6. Il selettore lingua apparirà automaticamente nel menu di navigazione

**Ottenere la chiave API Google:**

1. Vai su [Google Cloud Console](https://console.cloud.google.com/)
2. Crea un progetto (o usa uno esistente)
3. Abilita "Cloud Translation API"
4. Crea una credenziale API Key
5. (Consigliato) Limita la chiave al solo dominio del tuo sito

== Frequently Asked Questions ==

= Il plugin modifica il database WordPress? =
No. Le traduzioni vengono salvate come file JSON nella cartella `/wp-content/plugins/wp-autotranslate/cache/`. Il database WordPress non viene toccato.

= Quanto costa usare Google Translate API? =
Google offre 500.000 caratteri gratuiti al mese. Oltre questa soglia, il costo è circa $20 per milione di caratteri. Per la maggior parte dei siti piccoli/medi, il tier gratuito è sufficiente.

= Posso aggiungere altre lingue oltre a EN e IT? =
Sì. Nel pannello admin, nella sezione "Lingue disponibili", aggiungi una riga per ogni lingua nel formato `codice|Nome` (es. `fr|Français`).

= Il selettore lingua non appare nel menu. Cosa faccio? =
Assicurati che il campo "Posizione menu" nelle impostazioni corrisponda al `theme_location` del tuo tema (es. `primary`). In alternativa, usa lo shortcode `[wpat_switcher]`.

= Come svuoto la cache? =
Dal pannello **Impostazioni → AutoTranslate**, sezione "Stato cache", clicca su "Svuota cache".

== Changelog ==

= 1.5.0 =
* Nuova funzionalità: sezione "Sezioni da NON tradurre" nel backend per escludere ID/classi dalla traduzione
* Ottimizzazione: caching statico per get_supported_langs(), get_excluded_words(), cache TTL
* Fix: uso di gmdate() al posto di date() nella sitemap (standard WordPress)
* Fix: flush automatico della cache quando cambiano lingua sorgente o lingue disponibili
* Fix: rimosso error suppression (@unlink) nel flush cache alla versione
* Miglioramento: il parser delle sezioni escluse gestisce correttamente la nidificazione HTML

= 1.0.0 =
* Prima versione stabile

== Upgrade Notice ==

= 1.5.0 =
Aggiunta sezione backend per escludere ID/classi dalla traduzione. Ottimizzazioni performance e fix vari.

= 1.0.0 =
Prima release.
